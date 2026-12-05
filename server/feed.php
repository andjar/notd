<?php
// The change feed: every change has a number (seq). A client remembers the last
// number it has seen and asks for what came after, to update other devices.

declare(strict_types=1);

const FEED_LIMIT_MAX = 2000;

final class Feed
{
    /**
     * Changes after $since, oldest first, at most one entry per node (its latest change in this
     * page), each with the node as it is now (null once deleted). 'next' is the seq to ask from
     * next time; 'more' says whether there is more to fetch right away.
     */
    public static function since(PDO $pdo, int $since, int $limit = 500): array
    {
        $limit = max(1, min($limit, FEED_LIMIT_MAX));
        $since = max(0, $since);
        $inTx = $pdo->inTransaction();
        if (!$inTx) {
            $pdo->exec('BEGIN');
        }
        try {
            $minSeq = (int) ($pdo->query("SELECT value FROM meta WHERE key = 'changes_min_seq'")->fetchColumn() ?: 0);
            $st = $pdo->prepare('SELECT seq, node_id, op, clock, at FROM changes WHERE seq > ? ORDER BY seq LIMIT ?');
            $st->execute([$since, $limit]);
            $rows = $st->fetchAll();
            $latest = [];
            foreach ($rows as $row) {
                unset($latest[$row['node_id']]);              // keep only the newest, in feed order
                $latest[$row['node_id']] = $row;
            }
            $needIds = [];
            foreach ($latest as $row) {
                if ($row['op'] !== 'delete') {
                    $needIds[] = $row['node_id'];
                }
            }
            $nodes = [];
            foreach (array_chunk($needIds, 500) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $nst = $pdo->prepare("SELECT * FROM nodes WHERE id IN ($marks)");
                $nst->execute($chunk);
                foreach ($nst->fetchAll() as $nr) {
                    $nodes[$nr['id']] = Nodes::shape($nr);
                }
            }
            $lastSeq = $rows ? (int) end($rows)['seq'] : max(0, min($since, Ops::lastSeq($pdo)));
            if (!$inTx) {
                $pdo->exec('COMMIT');
            }
        } catch (Throwable $e) {
            if (!$inTx && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
        $changes = [];
        foreach ($latest as $row) {
            $node = $row['op'] === 'delete' ? null : ($nodes[$row['node_id']] ?? null);
            $changes[] = ['seq' => (int) $row['seq'], 'op' => $node === null ? 'delete' : $row['op'], 'id' => $row['node_id'],
                'clock' => $row['clock'], 'at' => (int) $row['at'], 'node' => $node];
        }
        $out = ['changes' => $changes, 'next' => $lastSeq, 'more' => count($rows) === $limit];
        if ($minSeq > 0 && $since > 0 && $since < $minSeq) {
            $out['reset'] = true;
        }
        return $out;
    }
}
