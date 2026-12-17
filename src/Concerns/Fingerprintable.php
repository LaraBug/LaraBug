<?php

declare(strict_types=1);

namespace LaraBug\Concerns;

interface Fingerprintable
{
    /**
     * The key LaraBug groups this exception into an issue by, in place of
     * where it was thrown and what it says. Return null to leave it to the
     * callback registered with LaraBug::fingerprintUsing(), if any.
     */
    public function larabugFingerprint(): ?string;
}
