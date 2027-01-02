<?php

namespace Lamb\StandardSite;

use Gimucco\Atproto\StateStoreInterface;

final class OwnerOAuthState implements StateStoreInterface
{
    public function save(string $state, array $data, int $ttlSeconds): void
    {
        $_SESSION['standardsite_oauth'] = [
            'state' => $state,
            'data' => $data,
            'expires' => time() + $ttlSeconds,
        ];
    }

    public function get(string $state): ?array
    {
        $pending = $_SESSION['standardsite_oauth'] ?? [];
        if (($pending['expires'] ?? 0) < time() || !hash_equals($pending['state'] ?? '', $state)) {
            return null;
        }
        return $pending['data'];
    }

    public function delete(string $state): void
    {
        if ($this->get($state) !== null) {
            unset($_SESSION['standardsite_oauth']);
        }
    }
}
