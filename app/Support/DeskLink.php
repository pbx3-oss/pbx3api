<?php

namespace App\Support;

use App\Models\Extension;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Optional one-to-one User ↔ ipphone.id link for desk-user self-service.
 */
final class DeskLink
{
    /**
     * @param  list<string>  $abilities
     * @param  list<string>  $allowedClusters
     * @return array{extension_id: ?string, allowed_clusters: list<string>}
     *
     * @throws ValidationException
     */
    public static function normalize(?string $extensionId, array $abilities, array $allowedClusters, bool $isAdmin, ?int $ignoreUserId = null): array
    {
        $extensionId = $extensionId !== null ? trim($extensionId) : '';
        $needsDesk = in_array('desk', $abilities, true);

        if ($extensionId === '') {
            if ($needsDesk) {
                throw ValidationException::withMessages([
                    'extension_id' => ['Desk users require a linked extension.'],
                ]);
            }

            return ['extension_id' => null, 'allowed_clusters' => $allowedClusters];
        }

        if (! Schema::hasTable('ipphone')) {
            throw ValidationException::withMessages([
                'extension_id' => ['Extension table is not available.'],
            ]);
        }

        $ext = Extension::query()->where('id', $extensionId)->first();
        if ($ext === null) {
            throw ValidationException::withMessages([
                'extension_id' => ['Linked extension was not found.'],
            ]);
        }

        $taken = User::query()
            ->where('extension_id', $extensionId)
            ->when($ignoreUserId !== null, fn ($q) => $q->where('id', '!=', $ignoreUserId))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages([
                'extension_id' => ['That extension is already linked to another user.'],
            ]);
        }

        $cluster = cluster_identifier_to_shortuid((string) ($ext->cluster ?? ''))
            ?? trim((string) ($ext->cluster ?? ''));

        if (! $isAdmin && $cluster !== '') {
            if ($allowedClusters === []) {
                $allowedClusters = [$cluster];
            } elseif (! in_array($cluster, $allowedClusters, true)) {
                $allowedClusters[] = $cluster;
            }
        }

        return ['extension_id' => $extensionId, 'allowed_clusters' => array_values(array_unique($allowedClusters))];
    }

    /**
     * @return array{id: string, pkey: string|null, shortuid: string|null, cluster: string|null, cname: string|null, desc: string|null}|null
     */
    public static function summary(?string $extensionId): ?array
    {
        $extensionId = trim((string) $extensionId);
        if ($extensionId === '' || ! Schema::hasTable('ipphone')) {
            return null;
        }
        $ext = Extension::query()->where('id', $extensionId)->first();
        if ($ext === null) {
            return null;
        }

        return [
            'id' => (string) $ext->id,
            'pkey' => $ext->pkey !== null ? (string) $ext->pkey : null,
            'shortuid' => $ext->shortuid !== null ? (string) $ext->shortuid : null,
            'cluster' => $ext->cluster !== null ? (string) $ext->cluster : null,
            'cname' => $ext->cname !== null ? (string) $ext->cname : null,
            'desc' => $ext->desc !== null ? (string) $ext->desc : null,
        ];
    }

    public static function clearForExtension(string $extensionId): void
    {
        $extensionId = trim($extensionId);
        if ($extensionId === '' || ! Schema::hasColumn('users', 'extension_id')) {
            return;
        }
        User::query()->where('extension_id', $extensionId)->update(['extension_id' => null]);
    }
}
