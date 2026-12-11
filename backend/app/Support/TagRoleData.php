<?php

namespace App\Support;

use App\Models\Tag;

final class TagRoleData
{
    /**
     * Normalize tag input: the legacy calc_balance flag maps to role (when role is not given), and only an
     * account keeps an initial balance. $currentRole is the stored role on an update (null on create).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function normalize(array $data, ?string $currentRole = null): array
    {
        if (!array_key_exists('role', $data) && array_key_exists('calc_balance', $data)) {
            $data['role'] = filter_var($data['calc_balance'], FILTER_VALIDATE_BOOL) ? Tag::ROLE_ACCOUNT : Tag::ROLE_CATEGORY;
        }
        unset($data['calc_balance']);

        if ($currentRole === null && !isset($data['role'])) {
            $data['role'] = Tag::ROLE_CATEGORY;
        }

        $role = $data['role'] ?? $currentRole;

        if ($role !== Tag::ROLE_ACCOUNT) {
            if ($currentRole !== null || array_key_exists('initial_balance', $data)) {
                $data['initial_balance'] = null;
            }
        } elseif (array_key_exists('initial_balance', $data) && $data['initial_balance'] !== null && $data['initial_balance'] !== '') {
            $data['initial_balance'] = round((float) $data['initial_balance'], 2);
        } elseif (array_key_exists('initial_balance', $data)) {
            $data['initial_balance'] = null;
        }

        return $data;
    }
}
