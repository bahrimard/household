<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Google;

/**
 * Kredensial OAuth Google. Prioritas: config(services.google.*) lalu variabel lingkungan proses.
 * Bila kosong, integrasi nyata dinonaktifkan dan adapter palsu dipakai.
 */
final class GoogleCredentials
{
    public const SCOPE_CALENDAR = 'https://www.googleapis.com/auth/calendar.events';

    public const SCOPE_YOUTUBE_UPLOAD = 'https://www.googleapis.com/auth/youtube.upload';

    public const SCOPE_YOUTUBE = 'https://www.googleapis.com/auth/youtube';

    public const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    /** @return list<string> */
    public static function scopes(): array
    {
        return [self::SCOPE_CALENDAR, self::SCOPE_YOUTUBE_UPLOAD, self::SCOPE_YOUTUBE];
    }

    public function clientId(): string
    {
        return (string) (config('services.google.client_id') ?: $this->environment('GOOGLE_CLIENT_ID'));
    }

    public function clientSecret(): string
    {
        return (string) (config('services.google.client_secret') ?: $this->environment('GOOGLE_CLIENT_SECRET'));
    }

    /**
     * Cadangan: variabel lingkungan proses (mis. dari Docker/hosting) agar tetap terbaca saat config di-cache.
     * Cara yang disarankan tetap config('services.google.*') (lihat permintaan perubahan lintas modul).
     */
    private function environment(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? $value : '';
    }

    public function configured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '';
    }

    public function redirectUri(): string
    {
        return (string) (config('services.google.integration_redirect') ?: $this->environment('GOOGLE_INTEGRATION_REDIRECT') ?: route('integrations.google.callback'));
    }
}
