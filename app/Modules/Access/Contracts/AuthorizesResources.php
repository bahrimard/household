<?php

declare(strict_types=1);

namespace App\Modules\Access\Contracts;

use App\Modules\Access\Data\ResourceContext;

/** Trait pembantu untuk controller: otorisasi server-side untuk user yang sedang login. */
trait AuthorizesResources
{
    protected function authorizeFor(string $permission, ?ResourceContext $context = null): void
    {
        app(Authorizer::class)->authorize(auth()->id() === null ? null : (string) auth()->id(), $permission, $context);
    }

    protected function can(string $permission, ?ResourceContext $context = null): bool
    {
        return app(Authorizer::class)->allows(auth()->id() === null ? null : (string) auth()->id(), $permission, $context);
    }
}
