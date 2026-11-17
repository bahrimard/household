<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Access\Contracts\AuthorizesResources;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Reporting\Infrastructure\Google\ConnectionStore;
use App\Modules\Reporting\Infrastructure\Google\GoogleApiException;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Infrastructure\Google\GoogleOAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Hubungkan/putuskan akun Google milik sendiri (Calendar + YouTube). */
final class IntegrationsController
{
    use AuthorizesResources;

    private const SESSION_KEY = 'google_integration_oauth';

    public function __construct(private readonly CurrentHousehold $current) {}

    public function index(Request $request, ConnectionStore $store, GoogleCredentials $credentials): View
    {
        $this->authorizeManage();

        return view('reporting::settings.integrations', [
            'connection' => $store->active((string) $request->user()->getAuthIdentifier()),
            'configured' => $credentials->configured(),
            'scopes' => GoogleCredentials::scopes(),
        ]);
    }

    public function connect(Request $request, GoogleOAuth $oauth): RedirectResponse
    {
        $this->authorizeManage();

        try {
            $started = $oauth->start((string) $request->user()->getAuthIdentifier());
        } catch (GoogleApiException $e) {
            return redirect()->route('settings.integrations')->withErrors(['google' => $e->getMessage()]);
        }
        $request->session()->put(self::SESSION_KEY, $started['session']);

        return redirect()->away($started['url']);
    }

    public function callback(Request $request, GoogleOAuth $oauth, Auditor $auditor): RedirectResponse
    {
        $this->authorizeManage();
        $userId = (string) $request->user()->getAuthIdentifier();
        $session = $request->session()->pull(self::SESSION_KEY); // sekali pakai

        if ($request->query('error')) {
            return redirect()->route('settings.integrations')->withErrors(['google' => 'Otorisasi Google dibatalkan.']);
        }

        try {
            $oauth->finish($userId, $session, $this->queryString($request, 'state'), $this->queryString($request, 'code'));
        } catch (GoogleApiException $e) {
            $auditor->record('integration.connect_failed', null, 'user', $userId, ['status' => $e->status], $userId);

            return redirect()->route('settings.integrations')->withErrors(['google' => $e->getMessage()]);
        }

        return redirect()->route('settings.integrations')->with('status', 'Akun Google terhubung.');
    }

    public function disconnect(Request $request, GoogleOAuth $oauth): RedirectResponse
    {
        $this->authorizeManage();
        $oauth->disconnect((string) $request->user()->getAuthIdentifier());

        return redirect()->route('settings.integrations')->with('status', 'Koneksi Google diputus.');
    }

    private function authorizeManage(): void
    {
        $householdId = $this->current->id();
        $this->authorizeFor('integrations.manage', $householdId === null ? null : ResourceContext::household($householdId));
    }

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }
}
