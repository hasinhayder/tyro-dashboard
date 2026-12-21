<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

function sidebarTestUser(array $roles = [], array $privileges = []): User {
    $user = new class extends User {
        public array $sidebarRoleSlugs = [];

        public array $sidebarPrivilegeSlugs = [];

        public function tyroRoleSlugs(): array {
            return $this->sidebarRoleSlugs;
        }

        public function hasPrivilege(string $ability): bool {
            return in_array($ability, $this->sidebarPrivilegeSlugs, true)
                || in_array('*', $this->sidebarPrivilegeSlugs, true);
        }
    };

    $user->sidebarRoleSlugs = $roles;
    $user->sidebarPrivilegeSlugs = $privileges;
    $user->forceFill(['id' => 1, 'name' => 'Sidebar Test User', 'email' => 'sidebar@example.com']);

    return $user;
}

function renderSidebarPartial(string $partial): string {
    return View::make('tyro-dashboard::partials.'.$partial)->render();
}

test('admin sidebar groups resources and keeps ungrouped resources in the default section', function () {
    config()->set('tyro-dashboard.resources', [
        'categories' => [
            'group' => 'Product & Inventory',
            'model' => 'App\\Models\\Category',
            'title' => 'Categories',
        ],
        'posts' => [
            'model' => 'App\\Models\\Post',
            'title' => 'Posts',
        ],
        'suppliers' => [
            'group' => 'Product & Inventory',
            'model' => 'App\\Models\\Supplier',
            'title' => 'Suppliers',
        ],
    ]);

    $this->actingAs(sidebarTestUser(['admin']));

    $html = renderSidebarPartial('admin-sidebar');

    expect($html)->toContain('<div class="sidebar-section-title">Product &amp; Inventory</div>')
        ->toContain('<div class="sidebar-section-title">Resources</div>')
        ->toContain('/dashboard/resources/categories')
        ->toContain('/dashboard/resources/posts')
        ->toContain('/dashboard/resources/suppliers');

    expect(strpos($html, 'Product &amp; Inventory'))->toBeLessThan(strpos($html, 'Categories'));
    expect(strpos($html, 'Suppliers'))->toBeLessThan(strpos($html, '<div class="sidebar-section-title">Resources</div>'));
});

test('custom url links render resolved url and target attributes', function () {
    config()->set('tyro-dashboard.resources', [
        'web_pos' => [
            'group' => 'Sales & POS',
            'title' => 'Web POS Terminal',
            'url' => '/pos',
            'target' => '_blank',
        ],
    ]);

    $this->actingAs(sidebarTestUser(['admin']));

    $html = renderSidebarPartial('admin-sidebar');

    expect($html)->toContain('href="'.url('/pos').'"')
        ->toContain('target="_blank"')
        ->toContain('rel="noopener noreferrer"')
        ->toContain('<div class="sidebar-section-title">Sales &amp; POS</div>')
        ->toContain('Web POS Terminal');
});

test('relative custom urls are marked active and absolute urls never are', function () {
    config()->set('tyro-dashboard.resources', [
        'web_pos' => [
            'group' => 'Sales & POS',
            'title' => 'Web POS Terminal',
            'url' => '/pos',
        ],
        'external' => [
            'group' => 'External',
            'title' => 'External Tool',
            'url' => 'https://example.com/pos',
        ],
    ]);

    $this->actingAs(sidebarTestUser(['admin']));
    $this->app->instance('request', Request::create('/pos/sell'));

    $html = renderSidebarPartial('admin-sidebar');

    expect($html)->toContain('href="'.url('/pos').'" class="sidebar-link active"')
        ->toContain('href="https://example.com/pos" class="sidebar-link "')
        ->not->toContain('href="https://example.com/pos" class="sidebar-link active"');
});

test('named route links resolve registered routes and skip unregistered ones', function () {
    Route::get('/sales-invoices', fn () => 'ok')->name('sales.index');
    app('router')->getRoutes()->refreshNameLookups();

    config()->set('tyro-dashboard.resources', [
        'sales_invoices' => [
            'group' => 'Sales & POS',
            'title' => 'Sales Invoices',
            'route' => 'sales.index',
        ],
        'missing_route' => [
            'group' => 'Sales & POS',
            'title' => 'Missing Route',
            'route' => 'does.not.exist',
        ],
    ]);

    $this->actingAs(sidebarTestUser(['admin']));

    $html = renderSidebarPartial('admin-sidebar');

    expect($html)->toContain('href="'.route('sales.index').'"')
        ->toContain('Sales Invoices')
        ->not->toContain('Missing Route');
});

test('privilege gates sidebar visibility for admins and non-admins', function () {
    config()->set('tyro-dashboard.resources', [
        'web_pos' => [
            'group' => 'Sales & POS',
            'title' => 'Web POS Terminal',
            'url' => '/pos',
            'privilege' => 'pos.sell',
        ],
    ]);

    $this->actingAs(sidebarTestUser(['admin']));
    expect(renderSidebarPartial('admin-sidebar'))->not->toContain('Web POS Terminal');

    $this->actingAs(sidebarTestUser(['admin'], ['pos.sell']));
    expect(renderSidebarPartial('admin-sidebar'))->toContain('Web POS Terminal');

    $this->actingAs(sidebarTestUser(['staff'], ['pos.sell']));
    expect(renderSidebarPartial('user-sidebar'))
        ->toContain('Web POS Terminal')
        ->toContain('href="'.url('/pos').'"');

    $this->actingAs(sidebarTestUser(['staff']));
    expect(renderSidebarPartial('user-sidebar'))->not->toContain('Web POS Terminal');
});

test('readonly roles still see resources and show_resources_menu hides them', function () {
    config()->set('tyro-dashboard.resources', [
        'posts' => [
            'model' => 'App\\Models\\Post',
            'title' => 'Posts',
            'readonly' => ['staff'],
        ],
    ]);
    config()->set('tyro-dashboard.features.show_resources_menu', true);

    $this->actingAs(sidebarTestUser(['staff']));
    expect(renderSidebarPartial('user-sidebar'))->toContain('Posts');

    $this->actingAs(sidebarTestUser(['admin']));
    expect(renderSidebarPartial('admin-sidebar'))->toContain('Posts');

    config()->set('tyro-dashboard.features.show_resources_menu', false);
    expect(renderSidebarPartial('admin-sidebar'))->not->toContain('Posts');
});
