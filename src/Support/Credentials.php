<?php

declare(strict_types=1);

namespace LaraBug\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * The keys this application sends with, as the config gives them: from the DSN
 * when there is a valid one, from the individual keys otherwise.
 *
 * @internal
 */
final class Credentials
{
    public function __construct(
        public readonly string $loginKey,
        public readonly string $projectKey,
        public readonly ?string $server = null,
    ) {
    }

    public static function fromConfig(Repository $config): self
    {
        $dsn = $config->get('larabug.dsn');

        if (is_string($dsn) && trim($dsn) !== '' && Dsn::isValid($dsn)) {
            $parsed = Dsn::make($dsn);

            return new self($parsed->getLoginKey(), $parsed->getProjectKey(), $parsed->getServer());
        }

        return new self(
            self::string($config->get('larabug.login_key')),
            self::string($config->get('larabug.project_key')),
        );
    }

    /**
     * Whether there is anything to send with. Without both keys every send is
     * refused, so an application that has not set them up (a local checkout, a
     * CI run) collects nothing and sends nothing.
     */
    public function isComplete(): bool
    {
        return trim($this->loginKey) !== '' && trim($this->projectKey) !== '';
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
