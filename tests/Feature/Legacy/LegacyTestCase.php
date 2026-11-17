<?php

declare(strict_types=1);

namespace Tests\Feature\Legacy;

use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Legacy\Application\DocumentService;
use App\Modules\Legacy\Models\Document;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Skenario dasar: pemilik rumah tangga + admin + anggota; disk dan Notifier palsu. */
abstract class LegacyTestCase extends FeatureTestCase
{
    protected User $owner;

    protected User $admin;

    protected User $member;

    protected Household $household;

    protected FakeNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->notifier = new FakeNotifier;
        $this->app->instance(Notifier::class, $this->notifier);

        $this->owner = World::user('Pemilik Warisan');
        $this->household = World::household($this->owner);
        $this->admin = World::member($this->household, $this->owner, 'admin', 'Admin Rumah');
        $this->member = World::member($this->household, $this->owner, 'member', 'Anggota Rumah');
    }

    protected function pdf(string $name = 'akta.pdf', string $marker = 'ISI-RAHASIA-AKTA'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$marker}\n%%EOF\n");
    }

    protected function service(): DocumentService
    {
        return app(DocumentService::class);
    }

    /** @param  array<string, mixed>  $meta */
    protected function makeDocument(?User $by = null, array $meta = [], ?UploadedFile $file = null): Document
    {
        $by ??= $this->owner;

        return $this->service()->create($by->id, $this->household->id, $meta + [
            'title' => 'Akta Kelahiran', 'category' => 'identity', 'classification' => 'highly_sensitive',
        ], $file ?? $this->pdf());
    }

    protected function login(User $user): static
    {
        app('auth')->forgetGuards();

        return $this->actingAs($user);
    }
}
