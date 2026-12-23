<?php

namespace HasinHayder\TyroDashboard\Tests\Feature;

use HasinHayder\Tyro\Providers\TyroServiceProvider;
use HasinHayder\TyroDashboard\Models\Media;
use HasinHayder\TyroDashboard\Providers\TyroDashboardServiceProvider;
use HasinHayder\TyroDashboard\Support\DashboardRoute;
use HasinHayder\TyroDashboard\Tests\TestCase;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

class SecurityUser extends Authenticatable {
    protected $table = 'users';

    protected $guarded = [];

    public function tyroRoleSlugs(): array {
        return [$this->name];
    }
}

class MediaSecurityTest extends TestCase {
    protected function getPackageProviders($app) {
        return [
            TyroServiceProvider::class,
            TyroDashboardServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app) {
        parent::defineEnvironment($app);

        $app['config']->set('tyro-dashboard.user_model', SecurityUser::class);
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
    }

    protected function setUp(): void {
        parent::setUp();

        $this->loadLaravelMigrations();
        $this->artisan('migrate')->run();
        Storage::fake('public');
    }

    /** The user's only role is their name. */
    private function user(string $role): SecurityUser {
        return SecurityUser::create(['name' => $role, 'email' => uniqid().'@example.com', 'password' => 'secret']);
    }

    private function mediaOwnedBy(SecurityUser $user): Media {
        return Media::create(['user_id' => $user->id, 'filename' => 'logo.png', 'path' => 'media/logo.png', 'disk' => 'public', 'mime_type' => 'image/png', 'size' => 1]);
    }

    /** A real 1x1 PNG followed by extra text, under whatever name the client picks. */
    private function pngNamed(string $name): UploadedFile {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

        // Not UploadedFile::fake(): that guesses the type from the name, not the content.
        $path = tempnam(sys_get_temp_dir(), 'media');
        file_put_contents($path, $png.'<script>1</script>');

        return new UploadedFile($path, $name, null, null, true);
    }

    private function upload(UploadedFile $file) {
        return $this->postJson(route(DashboardRoute::name('media.upload')), ['file' => $file]);
    }

    public static function mismatchedNames(): array {
        return [['shell.pht'], ['shell.php.'], ['page.html'], ['image.svg'], ['script.js'], ['noextension'], ['photo.jpg']];
    }

    #[DataProvider('mismatchedNames')]
    public function test_upload_rejects_a_name_that_does_not_match_the_content(string $name) {
        $this->actingAs($this->user('admin'));

        $this->upload($this->pngNamed($name))->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_admin_can_upload_and_the_extension_is_lowercased() {
        $this->actingAs($this->user('admin'));

        $this->upload($this->pngNamed('photo.PNG'))->assertOk();

        $this->assertStringEndsWith('.png', Media::sole()->path);
    }

    public function test_media_can_be_restricted_to_admins() {
        config(['tyro-dashboard.media.roles' => ['admin']]);
        $media = $this->mediaOwnedBy($this->user('admin'));

        foreach (['user', 'editor'] as $role) {
            $this->actingAs($this->user($role));

            $this->get(route(DashboardRoute::name('media')))->assertForbidden();
            $this->getJson(route(DashboardRoute::name('media.picker')))->assertForbidden();
            $this->getJson(route(DashboardRoute::name('media.categories.list')))->assertForbidden();
            $this->upload($this->pngNamed('a.png'))->assertForbidden();
            $this->patchJson(route(DashboardRoute::name('media.alt'), $media), ['alt_text' => 'x'])->assertForbidden();
            $this->deleteJson(route(DashboardRoute::name('media.destroy'), $media))->assertForbidden();
        }

        $this->assertSame(1, Media::count());
    }

    public function test_listed_roles_get_access_but_cannot_edit_other_users_media() {
        config(['tyro-dashboard.media.roles' => ['user']]);
        $media = $this->mediaOwnedBy($this->user('admin'));
        $member = $this->user('user');
        $this->actingAs($member);

        $this->upload($this->pngNamed('a.png'))->assertOk();
        $this->patchJson(route(DashboardRoute::name('media.alt'), $media), ['alt_text' => 'x'])->assertForbidden();
        $this->postJson(route(DashboardRoute::name('media.crop-resize'), $media), ['mode' => 'resize', 'replace' => true, 'resize_width' => 1])->assertForbidden();
        $this->assertNull($media->fresh()->alt_text);

        $own = $this->mediaOwnedBy($member);
        $this->patchJson(route(DashboardRoute::name('media.alt'), $own), ['alt_text' => 'mine'])->assertOk();
    }

    public function test_every_signed_in_user_has_access_by_default() {
        $this->actingAs($this->user('anything'));

        $this->getJson(route(DashboardRoute::name('media.picker')))->assertOk();
        $this->upload($this->pngNamed('a.png'))->assertOk();
    }

    public function test_the_env_variable_works_with_a_config_published_before_it_existed() {
        $_ENV['TYRO_DASHBOARD_MEDIA_ROLES'] = $_SERVER['TYRO_DASHBOARD_MEDIA_ROLES'] = 'admin';

        try {
            config(['tyro-dashboard.media' => ['max_size' => 1]]);
            (new TyroDashboardServiceProvider($this->app))->register();

            $this->assertSame(['admin'], config('tyro-dashboard.media.roles'));
            $this->assertSame(1, config('tyro-dashboard.media.max_size'));
        } finally {
            unset($_ENV['TYRO_DASHBOARD_MEDIA_ROLES'], $_SERVER['TYRO_DASHBOARD_MEDIA_ROLES']);
        }
    }
}
