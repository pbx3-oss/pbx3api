<?php

namespace App\Services\Cdr;

use App\Models\Trunk;
use Throwable;

/**
 * Home CDR direction: inbound / outbound / internal from channel legs.
 *
 * Spec: HOME_CDR_DIRECTION_REQUIREMENTS.md D5–D6.
 */
final class CdrDirectionClassifier
{
    /** @var list<string>|null lowercase trunk peers; null = resolve from config / trunks table */
    private ?array $resolvedPeers = null;

    /**
     * @param  list<string>|null  $trunkPeers  test override
     */
    public function __construct(
        private readonly ?array $trunkPeers = null,
    ) {}

    public function isHomeOriginChannel(?string $channel): bool
    {
        $ch = strtoupper(trim((string) $channel));

        return $ch === '' || ! str_starts_with($ch, 'LOCAL/');
    }

    public function peerFromChannel(?string $channel): string
    {
        $ch = trim((string) $channel);
        if ($ch === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9]+\/([^\/-]+)/', $ch, $m) !== 1) {
            return '';
        }

        return strtolower($m[1]);
    }

    public function isOffNodePeer(string $peer): bool
    {
        $peer = strtolower(trim($peer));
        if ($peer === '') {
            return false;
        }
        if (str_starts_with($peer, 'sbcsiteout')) {
            return true;
        }

        return in_array($peer, $this->trunkPeerSet(), true);
    }

    /**
     * @return 'inbound'|'outbound'|'internal'
     */
    public function direction(?string $channel, ?string $dstchannel): string
    {
        if ($this->isOffNodePeer($this->peerFromChannel($channel))) {
            return 'inbound';
        }
        if ($this->isOffNodePeer($this->peerFromChannel($dstchannel))) {
            return 'outbound';
        }

        return 'internal';
    }

    /** @return list<string> */
    public function trunkPeerSet(): array
    {
        if ($this->trunkPeers !== null) {
            return $this->normalizePeers($this->trunkPeers);
        }
        if ($this->resolvedPeers !== null) {
            return $this->resolvedPeers;
        }

        $configured = config('pbx3_cdr.trunk_peers');
        if (is_array($configured)) {
            $this->resolvedPeers = $this->normalizePeers($configured);

            return $this->resolvedPeers;
        }

        try {
            $rows = Trunk::query()->pluck('pkey')->all();
            $this->resolvedPeers = $this->normalizePeers($rows);
        } catch (Throwable) {
            $this->resolvedPeers = [];
        }

        return $this->resolvedPeers;
    }

    /**
     * @param  list<mixed>  $peers
     * @return list<string>
     */
    private function normalizePeers(array $peers): array
    {
        $out = [];
        foreach ($peers as $peer) {
            $p = strtolower(trim((string) $peer));
            if ($p !== '') {
                $out[$p] = true;
            }
        }

        return array_keys($out);
    }
}
