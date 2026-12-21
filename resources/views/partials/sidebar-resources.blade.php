@php
    $sidebarUser = auth()->user();
    $sidebarUserRoles =
        $sidebarUser && method_exists($sidebarUser, 'tyroRoleSlugs') ? $sidebarUser->tyroRoleSlugs() : [];

    $sidebarResources = $allResources ?? config('tyro-dashboard.resources', []);
    $sidebarGroups = [];

    foreach ($sidebarResources as $key => $resource) {
        if (! is_array($resource)) {
            continue;
        }

        $roles = $resource['roles'] ?? [];
        $readonly = $resource['readonly'] ?? [];
        $privilege = $resource['privilege'] ?? null;

        $hasRoleGate = ! empty($roles);
        $hasPrivilegeGate = ! empty($privilege);

        // Extra 'privilege' gates are optional; role/readonly rules match upstream behavior.
        if ($hasRoleGate || $hasPrivilegeGate) {
            $canAccess =
                ($hasRoleGate &&
                    (! empty(array_intersect($roles, $sidebarUserRoles)) ||
                        ! empty(array_intersect($readonly, $sidebarUserRoles)))) ||
                ($hasPrivilegeGate &&
                    $sidebarUser &&
                    method_exists($sidebarUser, 'hasPrivilege') &&
                    $sidebarUser->hasPrivilege((string) $privilege));

            if (! $canAccess) {
                continue;
            }
        }

        $linkUrl = null;
        $isActive = false;

        if (isset($resource['url'])) {
            $rawUrl = (string) $resource['url'];
            $linkUrl = url($rawUrl);
            $isActive = ! preg_match('#^https?://#i', $rawUrl) && request()->is(ltrim($rawUrl, '/') . '*');
        } elseif (isset($resource['route'])) {
            $routeName = (string) $resource['route'];

            if (! \Illuminate\Support\Facades\Route::has($routeName)) {
                continue;
            }

            $linkUrl = route($routeName);
            $isActive = request()->routeIs($routeName . '*');
        } else {
            $linkUrl = route($dashboardRoute::name('resources.index'), ['resource' => (string) $key]);
            $isActive = request()->is('*resources/' . $key . '*');
        }

        $sidebarGroups[$resource['group'] ?? 'Resources'][$key] = [
            'title' => $resource['title'] ?? ucfirst((string) $key),
            'icon' => $resource['icon'] ?? null,
            'url' => $linkUrl,
            'active' => $isActive,
            'target' => $resource['target'] ?? null,
        ];
    }
@endphp

@foreach($sidebarGroups as $groupName => $groupResources)
    <div class="sidebar-section">
        <div class="sidebar-section-title">{{ $groupName }}</div>
        @foreach($groupResources as $item)
            <a href="{{ $item['url'] }}"@if(!empty($item['target'])) target="{{ $item['target'] }}" rel="noopener noreferrer"@endif class="sidebar-link {{ $item['active'] ? 'active' : '' }}">
                @if(isset($item['icon']))
                    {!! $item['icon'] !!}
                @else
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                    </svg>
                @endif
                {{ $item['title'] }}
            </a>
        @endforeach
    </div>
@endforeach
