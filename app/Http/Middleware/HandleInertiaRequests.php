<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Accounts\Application\Queries\AccountSettings;
use App\Modules\Accounts\Application\Queries\OutOfOffice;
use App\Modules\Notifications\Application\Queries\Inbox;
use App\Modules\Projects\Application\Queries\Sidebar;
use App\Modules\Realtime\Application\Queries\CrdtSubjects;
use App\Modules\Tasks\Application\Queries\OpenTaskCounts;
use App\Modules\Tasks\Application\Queries\TaskTime;
use App\Modules\Tenancy\Application\Actions\Invitations;
use App\Modules\Tenancy\Application\Queries\AsPerson;
use App\Modules\Tenancy\Application\Queries\DeletedWorkspaces;
use App\Modules\Tenancy\Application\Queries\ShellWorkspaces;
use App\Modules\Tenancy\Application\Queries\WorkspaceIntegrations;
use App\Modules\Tenancy\Domain\WorkspaceContext;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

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
     * M5.5 (Figma 121:9984): every JSON answer says which build answered it, so an open tab learns
     * that a new version is out and offers to reload when it suits — nothing is lost.
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $response = parent::handle($request, $next);
        $version = $this->version($request);
        if ($version !== null && $version !== '') {
            $response->headers->set('X-Venttask-Version', $version);
        }

        return $response;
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
            // M6.1: where "Venture account (ventSSO)" leads (with a return_to back here).
            'ssoBase' => rtrim((string) config('services.ventsso.base_url'), '/'),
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
                    'user' => [
                        'sub' => $sub,
                        'name' => (string) $user->getAttribute('name'),
                        // M6.1: the avatar menu's header, the photo from ventSSO, and my out-of-office mark.
                        'email' => is_string($email = $user->getAttribute('email')) ? $email : null,
                        'photo' => is_string($photo = $user->getAttribute('photo_url')) && $photo !== '' ? $photo : null,
                        'away' => app(OutOfOffice::class)->activeFor([$sub])[$sub] ?? null,
                    ],
                    'workspaces' => app(ShellWorkspaces::class)->handle($sub),
                    ...$this->sidebar(),
                    // Unread Inbox lines per workspace (the badge and the switcher's dots), across all of mine.
                    'unread' => app(AsPerson::class)->run($sub, fn (): array => app(Inbox::class)->unreadByWorkspace($sub)),
                    // spec 5.5: my pending invitations, in the switcher (accept / decline on their page).
                    // M6.4 T5: my running timer for the topbar pill (the task only when it runs in this workspace).
                    'timer' => app(TaskTime::class)->running($sub, app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null),
                    // M6.12: my deleted workspaces still in their 30-day window (the switcher's way back to them).
                    'deleted' => count(app(DeletedWorkspaces::class)->ownedBy($sub)),
                    'invitations' => array_values(array_map(
                        fn (array $i): array => ['id' => $i['id'], 'name' => $i['workspace']['name'], 'href' => '/invitations/'.$i['id']],
                        array_filter(app(Invitations::class)->mine($sub), fn (array $i): bool => $i['state'] === 'pending'),
                    )),
                ];
            },
        ];
    }

    /**
     * The open workspace's sidebar (M6.1 N3, N4, U6): the projects I may see (icon, colour, folder and
     * their open-task counter) in my order, my favourites, the folders that hold something I may see,
     * my collapsed folders. Empty outside a workspace-scoped page.
     *
     * @return array{projects: list<array<string, mixed>>, sidebar: array<string, mixed>|null, ai: bool, crdt: bool}
     */
    private function sidebar(): array
    {
        $context = app()->bound(WorkspaceContext::class) ? app(WorkspaceContext::class) : null;
        if (! $context instanceof WorkspaceContext || ! $context->isScoped()) {
            return ['projects' => [], 'sidebar' => null, 'ai' => false, 'crdt' => false];
        }

        $sidebar = app(Sidebar::class)->for($context);
        $counts = app(OpenTaskCounts::class)->forProjects(array_column($sidebar['projects'], 'id'));
        $projects = array_map(fn (array $p): array => [...$p, 'open' => $counts[$p['id']] ?? 0], $sidebar['projects']);
        unset($sidebar['projects']);

        // M6.9 (Figma 146:24278 dev note 2): the ✨ / ⌘J / ⌘K entries exist only where the workspace turned the
        // assistant on — and never for a guest.
        $ai = $context->role !== 'guest' && app(WorkspaceIntegrations::class)->of((string) $context->workspaceId, 'ai')['enabled'];

        // M7.11 (ADR-0024): the task description is edited together (flag venttask.features.crdt, off by default).
        return ['projects' => $projects, 'sidebar' => $sidebar, 'ai' => $ai, 'crdt' => CrdtSubjects::enabled('task_description')];
    }
}
