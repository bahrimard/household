<?php

declare(strict_types=1);

namespace App\Modules\Communication\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Communication\Application\ChildPolicyService;
use App\Modules\Communication\Domain\ChildChatPolicy;
use App\Modules\Family\Contracts\CurrentHousehold;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Pengaturan obrolan anak oleh wali (ditegakkan di server oleh ConversationAccess). */
final class ChildPolicyController
{
    use AuthorizesResources;

    public function __construct(
        private readonly CurrentHousehold $current,
        private readonly ChildPolicyService $policies,
    ) {}

    public function index(Request $request): View
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('chat.use', ResourceContext::household($householdId));

        return view('communication::policies.index', [
            'children' => $this->policies->manageableChildren((string) $request->user()->id, $householdId),
            'options' => collect(ChildChatPolicy::cases())->mapWithKeys(fn (ChildChatPolicy $p) => [$p->value => $p->label()])->all(),
        ]);
    }

    public function update(Request $request, string $person): RedirectResponse
    {
        $householdId = $this->current->requireId();
        $this->authorizeFor('chat.use', ResourceContext::household($householdId));
        $data = $request->validate(['policy' => ['required', 'in:allowed,restricted,disabled']]);

        $this->policies->set((string) $request->user()->id, $householdId, $person, ChildChatPolicy::from($data['policy']));

        return back()->with('status', 'Pengaturan obrolan anak diperbarui.');
    }
}
