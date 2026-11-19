<?php

declare(strict_types=1);

namespace App\Modules\Family\Http\Controllers;

use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\Person;
use App\Modules\Family\Models\RelationshipType;
use App\Modules\Identity\Contracts\GoogleSignIn;
use App\Modules\Identity\Contracts\UserDirectory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Halaman publik tautan undangan: tamu diarahkan masuk/daftar dulu, lalu kembali ke tautan yang sama. */
final class InvitationController
{
    public function show(Request $request, string $token, InvitationService $service, UserDirectory $users, GoogleSignIn $google): View
    {
        $invitation = $service->findByToken($token);
        if ($invitation === null) {
            return view('family::invitations.show', ['invitation' => null]);
        }

        if (! $request->user()) {
            $request->session()->put('url.intended', route('invitations.show', $token));
        }

        $relationship = null;
        if ($invitation->relationship_type_id !== null && $invitation->relationship_person_id !== null) {
            $type = RelationshipType::query()->find($invitation->relationship_type_id);
            $other = Person::query()->find($invitation->relationship_person_id);
            if ($type !== null && $other !== null) {
                $label = $invitation->relationship_as === 'from' ? $type->label : $type->inverse_label;
                $relationship = "Anda diusulkan sebagai {$label} dari {$other->full_name}";
            }
        }

        return view('family::invitations.show', [
            'invitation' => $invitation,
            'household' => Household::query()->find($invitation->household_id),
            'relationship' => $relationship,
            'token' => $token,
            'googleEnabled' => $google->enabled(),
            'accountExists' => $users->findByEmail($invitation->email) !== null,
            'emailMismatch' => $request->user() && mb_strtolower($request->user()->email) !== $invitation->email,
        ]);
    }

    public function accept(Request $request, string $token, InvitationService $service, CurrentHousehold $current): RedirectResponse
    {
        $user = $request->user();
        $invitation = $service->accept($token, (string) $user->id, $user->email, $request->boolean('confirm_relationship'));

        if ($invitation->status === 'accepted') {
            $current->switchTo($invitation->household_id);

            return redirect()->route('dashboard')->with('status', 'Anda sekarang anggota rumah tangga ini.');
        }

        return redirect()->route('dashboard')->with('status', 'Undangan diterima. Menunggu persetujuan pengelola rumah tangga.');
    }
}
