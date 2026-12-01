<?php

declare(strict_types=1);

namespace App\Services\Order\Document;

use Illuminate\Support\Facades\DB;

final class ReviewSourceRebind
{
    private const array TABLES = ['sources', 'bindings', 'inbox', 'hints', 'cursors', 'quarantine', 'capabilities'];

    public function run(string $from, string $to, string $actor, ?string $confirmation, bool $automatic = false, bool $detach = false): array
    {
        return DB::transaction(function () use ($from, $to, $actor, $confirmation, $automatic, $detach) {
            $revision = ReviewState::sourceRevision(lock: true);
            $current = ! $detach || ($from === $to && ReviewSource::identity() === $from);
            if ($detach) {
                $to = ReviewEvent::hash(['detached', $from, $revision]);
            }
            $old = $this->counts($from);
            $new = $this->counts($to);
            $alias = DB::table('certum_review_source_aliases')->where('old_source', $from)->value('source');
            $reverseAlias = DB::table('certum_review_source_aliases')->where('old_source', $to)->value('source');
            $hasTargetHistory = array_sum($new) > $new['sources'];
            $fingerprint = ReviewEvent::hash([$from, $to, $old, $new, $this->bindingFingerprint($from), $alias, $reverseAlias]);
            $result = match (true) {
                ! $current => 'source_changed',
                $from === $to || ($alias === $to && array_sum($old) === 0) => 'unchanged',
                $alias !== null || $hasTargetHistory || ($reverseAlias !== null && $reverseAlias !== $from) => 'target_conflict',
                array_sum($old) === 0 => 'unknown_source',
                ! $automatic && ! $detach && $old['bindings'] === 0 => 'binding_unverified',
                $confirmation === null && ! $automatic => 'dry_run',
                ! $automatic && ! hash_equals($fingerprint, $confirmation) => 'stale_dry_run',
                default => 'applied',
            };

            if ($result === 'applied') {
                if ($old['sources'] > 0) {
                    DB::table('certum_review_sources')->where('source', $to)->delete();
                }
                $this->move($from, $to, $detach);
                if ($detach) {
                    DB::table('certum_review_source_aliases')->where('source', $from)->delete();
                } else {
                    DB::table('certum_review_source_aliases')->where('old_source', $to)->delete();
                    DB::table('certum_review_source_aliases')->where('source', $from)->update(['source' => $to]);
                    DB::table('certum_review_source_aliases')->insert(['old_source' => $from, 'source' => $to]);
                }
                DB::table('certum_review_state')->where('id', 1)->increment('source_revision');
            }

            if ($automatic || $confirmation !== null) {
                DB::table('certum_review_source_changes')->insert([
                    'old_source' => $from, 'new_source' => $to, 'actor' => $actor,
                    'fingerprint' => $fingerprint, 'result' => $result,
                    'counts' => json_encode($old, JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
            }

            return ['result' => $result, 'fingerprint' => $fingerprint, 'from' => $old, 'to' => $new];
        }, 3);
    }

    public function initialize(): void
    {
        $legacy = ReviewSource::legacyIdentity();
        $source = ReviewSource::identity();
        if ($legacy === null || $source === null) {
            return;
        }

        if (array_sum($this->counts($legacy)) > 0) {
            $this->run($legacy, $source, 'migration', null, automatic: true);
        }
        // A freshly configured slot establishes its cutoff only on the first verified page.
        ReviewState::instanceId();
    }

    private function counts(string $source): array
    {
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = DB::table('certum_review_'.$table)->where('source', $source)->count();
        }

        return $counts;
    }

    private function bindingFingerprint(string $source): string
    {
        $context = hash_init('sha256');
        foreach (DB::table('certum_review_bindings')->where('source', $source)->orderBy('id')->cursor() as $binding) {
            hash_update($context, ReviewEvent::hash((array) $binding));
        }
        foreach (DB::table('certum_review_cursors')->where('source', $source)->orderBy('stream')->cursor() as $cursor) {
            hash_update($context, ReviewEvent::hash((array) $cursor));
        }

        return hash_final($context);
    }

    private function move(string $from, string $to, bool $detach): void
    {
        foreach (['sources', 'bindings', 'inbox', 'hints', 'quarantine'] as $table) {
            DB::table('certum_review_'.$table)->where('source', $from)->update(['source' => $to]);
        }
        // Authorization and transport health must be confirmed against the new address.
        DB::table('certum_review_capabilities')->where('source', $from)->delete();

        $cursors = DB::table('certum_review_cursors')->where('source', $from);
        foreach ((clone $cursors)->orderBy('stream')->get() as $cursor) {
            $order = (int) $cursor->local_order_id;
            $upstream = (int) $cursor->upstream_order_id;
            $regular = ReviewEvent::hash([$from, $order, $upstream, null]);
            $next = match ($cursor->stream) {
                ReviewEvent::hash(['review_stream_2', $from, $order, $upstream, null]) => ReviewEvent::hash(['review_stream_2', $to, $order, $upstream, null]),
                $regular => ReviewEvent::hash([$to, $order, $upstream, null]),
                ReviewEvent::hash(['periodic-older', $from]) => ReviewEvent::hash(['periodic-older', $to]),
                ReviewEvent::hash(['periodic', $from]) => ReviewEvent::hash(['periodic', $to]),
                ReviewEvent::hash(['periodic-priority', $from]) => ReviewEvent::hash(['periodic-priority', $to]),
                // Keep unknown windows available without occupying a stream the next account will use.
                default => $detach ? ReviewEvent::hash(['detached-cursor', $to, $cursor->stream]) : $cursor->stream,
            };
            (clone $cursors)->where('stream', $cursor->stream)->update(['stream' => $next, 'source' => $to]);
        }
    }
}
