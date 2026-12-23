<?php

namespace HasinHayder\TyroDashboard\Tests\Feature;

use HasinHayder\Tyro\Providers\TyroServiceProvider;
use HasinHayder\TyroDashboard\Models\Media;
use HasinHayder\TyroDashboard\Providers\TyroDashboardServiceProvider;
use HasinHayder\TyroDashboard\Support\DashboardRoute;
use HasinHayder\TyroDashboard\Tests\TestCase;
use HasinHayder\TyroDashboard\Traits\HasProfilePhoto;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class PhotoUser extends Authenticatable {
    use HasProfilePhoto;

    protected $table = 'users';

    protected $guarded = [];

    public function tyroRoleSlugs(): array {
        return ['user'];
    }
}

class ProfilePhotoUploadTest extends TestCase {
    protected function getPackageProviders($app) {
        return [TyroServiceProvider::class, TyroDashboardServiceProvider::class];
    }

    protected function defineEnvironment($app) {
        parent::defineEnvironment($app);

        $app['config']->set('tyro-dashboard.user_model', PhotoUser::class);
        $app['config']->set('tyro-dashboard.features.profile_photo_upload', true);
        $app['config']->set('tyro-dashboard.media.roles', ['admin']);
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
    }

    private PhotoUser $user;

    protected function setUp(): void {
        parent::setUp();

        $this->loadLaravelMigrations();
        $this->artisan('migrate')->run();
        Storage::fake('public');

        $this->user = PhotoUser::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'secret']);
        $this->actingAs($this->user);
    }

    private function save(array $data = []) {
        return $this->put(route(DashboardRoute::name('profile.update')), $data + ['name' => 'Member', 'email' => 'member@example.com']);
    }

    public function test_user_without_media_access_gets_a_file_input_instead_of_the_picker() {
        $this->get(route(DashboardRoute::name('profile')))
            ->assertOk()
            ->assertSee('name="profile_photo"', false)
            ->assertDontSee('name="profile_photo_url"', false);
    }

    public function test_user_with_media_access_still_gets_the_picker() {
        config(['tyro-dashboard.media.roles' => ['*']]);

        $this->get(route(DashboardRoute::name('profile')))
            ->assertOk()
            ->assertSee('name="profile_photo_url"', false)
            ->assertDontSee('name="profile_photo"', false);
    }

    public function test_upload_goes_to_the_profile_folder_and_replaces_the_old_file() {
        $this->save(['profile_photo' => UploadedFile::fake()->image('one.png')])->assertSessionHasNoErrors();
        $first = $this->user->fresh()->profile_photo_path;

        $this->save(['profile_photo' => UploadedFile::fake()->image('two.jpg')])->assertSessionHasNoErrors();
        $second = $this->user->fresh()->profile_photo_path;

        $this->assertStringStartsWith(config('tyro-dashboard.profile_photo.directory').'/', $second);
        Storage::disk('public')->assertExists($second);
        Storage::disk('public')->assertMissing($first);
        $this->assertSame(0, Media::count());
    }

    public function test_only_images_with_an_image_extension_are_accepted() {
        $png = UploadedFile::fake()->image('x.png')->get();

        foreach ([['notes.pdf', '%PDF-1.4'], ['page.html', $png]] as [$name, $content]) {
            // A real temp file, so the type comes from the content and not the name.
            $path = tempnam(sys_get_temp_dir(), 'photo');
            file_put_contents($path, $content);

            $this->save(['profile_photo' => new UploadedFile($path, $name, null, null, true)])
                ->assertSessionHasErrors('profile_photo');
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_library_paths_cannot_be_set_without_media_access() {
        $this->save(['profile_photo_url' => '/storage/media/someone-else.png'])->assertSessionHasNoErrors();

        $this->assertNull($this->user->fresh()->profile_photo_path);
    }

    public function test_photo_can_be_removed_without_deleting_library_files() {
        Storage::disk('public')->put('media/library.webp', 'x');
        $this->user->forceFill(['profile_photo_path' => 'media/library.webp'])->save();

        $this->save(['remove_photo' => '1'])->assertSessionHasNoErrors();

        $this->assertNull($this->user->fresh()->profile_photo_path);
        Storage::disk('public')->assertExists('media/library.webp');
    }
}
