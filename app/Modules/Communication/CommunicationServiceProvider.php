<?php

declare(strict_types=1);

namespace App\Modules\Communication;

use App\Modules\Communication\Application\CommunicationListeners;
use App\Modules\Communication\Application\GuardianDirectory;
use App\Modules\Communication\Infrastructure\CommunicationDataExporter;
use App\Modules\Communication\Infrastructure\RelationshipGuardianDirectory;
use App\Modules\Communication\Infrastructure\UnreadChatWidget;
use App\Modules\Family\Events\HouseholdCreated;
use App\Modules\Family\Events\MemberJoined;
use App\Modules\Family\Events\MemberRemoved;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\ModuleProvider;
use App\Shared\Support\NavRegistry;
use Illuminate\Support\Facades\Event;

final class CommunicationServiceProvider extends ModuleProvider
{
    protected function module(): string
    {
        return 'Communication';
    }

    public function register(): void
    {
        $this->app->bind(GuardianDirectory::class, RelationshipGuardianDirectory::class);
        $this->app->tag([CommunicationDataExporter::class], PersonalDataExporter::TAG);
        $this->app->tag([UnreadChatWidget::class], DashboardWidget::TAG);
    }

    protected function bootModule(): void
    {
        Event::listen(HouseholdCreated::class, [CommunicationListeners::class, 'onHouseholdCreated']);
        Event::listen(MemberJoined::class, [CommunicationListeners::class, 'onMemberJoined']);
        Event::listen(MemberRemoved::class, [CommunicationListeners::class, 'onMemberRemoved']);
        Event::listen(UserAnonymized::class, [CommunicationListeners::class, 'onUserAnonymized']);

        $this->app->make(NavRegistry::class)->add('chat', 'Komunikasi', 'chat.index', 50, 'chat.use', 'chat.*');
    }
}
