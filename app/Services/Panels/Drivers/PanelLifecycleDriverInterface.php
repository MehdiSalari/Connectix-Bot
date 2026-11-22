<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

/**
 * Remote account lifecycle supported by the legacy v8 panel drivers.
 *
 * Kept separate from PanelDriverInterface so connection-only integrations can
 * be added without pretending they can provision accounts.
 */
interface PanelLifecycleDriverInterface extends PanelDriverInterface
{
    public function create(string $username, int $days, float $gb, int $devices, string $note): string;

    /** Normalized account details, or null when the remote account is absent. */
    public function get(string $remote): ?array;

    public function renew(string $remote, int $days, float $gb, int $devices, string $note): void;

    public function delete(string $remote): void;

    public function setEnabled(string $remote, bool $enabled): void;

    public function resetTraffic(string $remote): void;

    public function setLimit(string $remote, int $limitBytes): void;

    /** Rotate the direct subscription credential, if this panel supports it. */
    public function revokeSub(string $remote): bool;
}
