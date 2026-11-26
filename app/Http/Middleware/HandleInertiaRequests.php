<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Tenancy\Application\Queries\ShellWorkspaces;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'locale' => app()->getLocale(),
            'preferences' => fn (): ?array => is_string($sub = $request->user()?->getAuthIdentifier())
                ? app(AccountSettings::class)->preferences($sub)
                : null,
            // The app shell: who is signed in and the workspace switcher's list.
            'shell' => function () use ($request): ?array {
                $user = $request->user();
                $sub = $user?->getAuthIdentifier();
                if (! is_string($sub)) {
                    return null;
                }

                return [
                    'user' => ['name' => (string) $user->getAttribute('name')],
                    'workspaces' => app(ShellWorkspaces::class)->handle($sub),
                ];
            },
        ];
    }
}
