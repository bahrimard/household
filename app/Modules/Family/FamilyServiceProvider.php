<?php

declare(strict_types=1);

namespace App\Modules\Family;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Application\PersonLifecycleListeners;
use App\Modules\Family\Console\BackfillHouseholdRegions;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\GuardianLookup;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\InvitationGateway;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Family\Http\Middleware\EnsureHousehold;
use App\Modules\Family\Infrastructure\CurrentHouseholdResolver;
use App\Modules\Family\Infrastructure\FamilyDataExporter;
use App\Modules\Family\Infrastructure\FamilyDirectory;
use App\Modules\Family\Infrastructure\FamilyGuardianLookup;
use App\Modules\Family\Infrastructure\FamilyInvitationGateway;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Identity\Events\UserRegistered;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;

final class FamilyServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Family';
    }

    public function register(): void
    {
        $this->app->singleton(FamilyDirectory::class);
        $this->app->bind(HouseholdDirectory::class, FamilyDirectory::class);
        $this->app->bind(MembershipLookup::class, FamilyDirectory::class);
        $this->app->bind(PersonDirectory::class, FamilyDirectory::class);
        $this->app->bind(GuardianLookup::class, FamilyGuardianLookup::class);
        $this->app->bind(InvitationGateway::class, FamilyInvitationGateway::class);
        $this->app->scoped(CurrentHousehold::class, CurrentHouseholdResolver::class);

        $this->app->singleton(NavRegistry::class);
        $this->app->tag([FamilyDataExporter::class], PersonalDataExporter::TAG);

        // Grup middleware untuk semua halaman yang butuh rumah tangga aktif (web dan API).
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('household.ensure', EnsureHousehold::class);
        $router->middlewareGroup('household', ['auth', 'verified', 'household.ensure']);
        $router->middlewareGroup('household.api', ['auth:sanctum', 'verified', 'household.ensure']);
    }

    protected function bootModule(): void
    {
        Event::listen(UserRegistered::class, [PersonLifecycleListeners::class, 'onUserRegistered']);
        Event::listen(UserAnonymized::class, [PersonLifecycleListeners::class, 'onUserAnonymized']);

        if ($this->app->runningInConsole()) {
            $this->commands([BackfillHouseholdRegions::class]);
        }

        $nav = $this->app->make(NavRegistry::class);
        $nav->add('dashboard', 'Dashboard', 'dashboard', 10);
        $nav->add('household', 'Rumah Tangga', 'household.show', 20, null, 'household.*');
        $nav->add('family', 'Keluarga', 'family.index', 25, null, 'family.*');

        // Data untuk layout utama: menu (difilter per izin), daftar & rumah tangga aktif.
        View::composer('components.layouts.app', function ($view) {
            $user = auth()->user();
            if ($user === null) {
                return;
            }
            $userId = (string) $user->getAuthIdentifier();
            $current = $this->app->make(CurrentHousehold::class);
            $households = $this->app->make(HouseholdDirectory::class)->forUser($userId);
            $currentView = $current->view();

            $authorizer = $this->app->make(Authorizer::class);
            $nav = collect($this->app->make(NavRegistry::class)->all())->filter(function (array $item) use ($authorizer, $userId, $currentView) {
                if ($item['permission'] === null) {
                    return true;
                }

                return $currentView !== null && $authorizer->allows($userId, $item['permission'], ResourceContext::household($currentView->id));
            })->all();

            // Lencana notifikasi: modul Planning bersifat opsional bagi layout.
            $counterContract = 'App\\Modules\\Planning\\Contracts\\UnreadNotificationCounter';
            $unread = $this->app->bound($counterContract) ? $this->app->make($counterContract)->unreadCount($userId) : null;

            $view->with(['nav' => $nav, 'households' => $households, 'currentHousehold' => $currentView, 'unreadNotifications' => $unread]);
        });
    }
}
