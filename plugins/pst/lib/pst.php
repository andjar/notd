<?php
// Reading Outlook data files (.pst, MS-PST), Outlook 2003 and later (Unicode).
// Read-only, a piece at a time, so archives of many gigabytes work in little
// memory. The layers, bottom up:
//
//   NDB  pages of two B-trees: nodes (nid -> data and subnodes) and blocks
//        (bid -> where its bytes are); data longer than a block is a list of
//        blocks (XBLOCK); a node's subnodes are a tree of their own.
//   LTP  inside a node, a heap (HN) of small allocations; on it a B-tree
//        (BTH); a property context (PC: one item's properties) and a table
//        context (TC: rows and columns, such as a folder's messages).
//   Messaging  folders under the store's top folder, messages in a folder's
//        contents table, recipients and attachments in a message's subnodes.
//
//     $pst = new Pst('archive.pst');
//     foreach ($pst->folders() as $f) foreach ($pst->messages($f['nid']) as $nid) $mail = $pst->message($nid);
//
// A message comes out in the shape of MailMessage::parse (see the mail plugin),
// built by the same code as an Outlook .msg file's.

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/mail/lib/msg.php';

final class Pst
{
    private const NID_STORE = 0x21;
    private const NID_ROOT = 0x122;
    private const NID_RECIPIENTS = 0x692;
    private const NID_ATTACHMENTS = 0x671;
    private const NID_NAME_TO_ID_MAP = 0x61;
    /** Property sets of named properties, as their GUIDs' bytes (MS-OXPROPS 1.3.2). */
    public const PSETID_APPOINTMENT = '0220060000000000c000000000000046';
    public const PSETID_MEETING = '90dad86e0b451b1098da00aa003f1305';
    private const PS_MAPI = '2803020000000000c000000000000046';
    private const PS_PUBLIC_STRINGS = '2903020000000000c000000000000046';
    /** NDB_CRYPT_PERMUTE: each byte of a data block through this table (MS-PST 5.1). */
    private const PERMUTE = '47f1b4e60b6a7248854e9eebe2f89453e0bba002e85a09abdbe3bac67cc310dd39059630f53760828cc9134a6b1df3fb8f2697ca911701c4322d6e3195ffd923'
        . 'd1005e79dc443b1a28c5615720903d83b943be67d2464276c06d5b7eb20f16293ca903540dda5ddff6b7c762cd8d06d3695c86d614f7a56675acb1e94521700c'
        . '879f74a4224c6fbf1f56aa2eb3783350b0a392bccf191ca763cb1e4d3e4b1b9b4fe7f0eead3ab55904ea40552551e57a893868527bfc27aed7bdfa07f4cc8e5f'
        . 'ef359c842b15d5773449b6120a7f7188fd9d18417d93d8582ccefe24afdeb836c8a180a69998a82f0e816573e4c2a28ad4e111d0088b2af2ed9a643fc16cf9ec';

    /** @var resource */
    private $file;
    private int $nbt;
    private int $bbt;
    private bool $permute;
    private string $from;
    private string $to;
    private array $pages = [];
    private ?array $named = null;

    public function __construct(string $path)
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException("Cannot open $path.");
        }
        $this->file = $file;
        $h = $this->read(0, 564);
        if (!str_starts_with($h, '!BDN') || substr($h, 8, 2) !== 'SM') {
            throw new RuntimeException('This is not an Outlook data file (.pst).');
        }
        $version = unpack('v', $h, 10)[1];
        if ($version === 14 || $version === 15) {
            throw new RuntimeException('This is an Outlook 97–2002 data file. Open it in a newer Outlook and export it as a .pst file first.');
        }
        if ($version !== 23) {
            throw new RuntimeException("This kind of Outlook data file (version $version) is not read; only .pst files from Outlook 2003 and later.");
        }
        $this->nbt = unpack('P', $h, 224)[1];                   // ROOT.BREFNBT.ib
        $this->bbt = unpack('P', $h, 240)[1];                   // ROOT.BREFBBT.ib
        $crypt = ord($h[513]);
        if ($crypt === 2) {
            throw new RuntimeException('This data file uses Outlook\'s "high" encryption, which is not read. Export it again from Outlook without it.');
        }
        if ($crypt !== 0 && $crypt !== 1) {
            throw new RuntimeException("This data file uses an unsupported encryption method ($crypt).");
        }
        $this->permute = $crypt === 1;
        $this->from = implode('', array_map('chr', range(0, 255)));
        $this->to = (string) hex2bin(self::PERMUTE);
        if (strlen($this->to) !== 256) {
            throw new LogicException('The decoding table is damaged.');
        }
    }

    public function __destruct()
    {
        fclose($this->file);
    }

    // --- NDB -----------------------------------------------------------------------------------

    private function read(int $at, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        if (fseek($this->file, $at) !== 0) {
            throw new RuntimeException('This data file is damaged (a pointer lies outside it).');
        }
        $bytes = fread($this->file, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new RuntimeException('This data file is damaged or cut short.');
        }
        return $bytes;
    }

    private function page(int $ib): string
    {
        if (!isset($this->pages[$ib])) {
            if (count($this->pages) > 2000) {
                $this->pages = [];
            }
            $this->pages[$ib] = $this->read($ib, 512);
        }
        return $this->pages[$ib];
    }

    /** Looks $key up in a B-tree: the node tree gives [bidData, bidSub], the block tree [ib, cb]. */
    private function lookup(int $root, int $key, bool $nodes): ?array
    {
        $ib = $root;
        for ($depth = 0; $depth < 12; $depth++) {
            $page = $this->page($ib);
            ['count' => $count, 'size' => $size, 'level' => $level] = unpack('Ccount/Cmax/Csize/Clevel', $page, 488);
            if (ord($page[496]) !== ($nodes ? 0x81 : 0x80) || $count > 488 / max(1, $size)) {
                throw new RuntimeException('This data file is damaged (a page of its index cannot be read).');
            }
            if ($level > 0) {
                $next = null;
                for ($i = 0; $i < $count; $i++) {
                    $o = $i * $size;
                    if ($o + 24 > 488) {
                        throw new RuntimeException('This data file is damaged (an index branch is cut short).');
                    }
                    if (unpack('P', $page, $o)[1] > $key) {
                        break;
                    }
                    $next = unpack('P', $page, $o + 16)[1];
                }
                if ($next === null) {
                    return null;
                }
                $ib = $next;
                continue;
            }
            for ($i = 0; $i < $count; $i++) {
                $o = $i * $size;
                $need = $nodes ? 24 : 18;
                if ($o + $need > 488) {
                    throw new RuntimeException('This data file is damaged (an index entry is cut short).');
                }
                $k = unpack('P', $page, $o)[1];
                if ($nodes ? ($k & 0xFFFFFFFF) === $key : ($k & ~1) === ($key & ~1)) {
                    return $nodes ? array_values(unpack('Pdata/Psub', $page, $o + 8)) : array_values(unpack('Pib/vcb', $page, $o + 8));
                }
            }
            return null;
        }
        throw new RuntimeException('This data file is damaged (its index is too deep).');
    }

    /** The data of a block, as the data blocks it is made of (decoded). */
    private function blocks(int $bid, int $depth = 0, int &$totalBytes = 0): array
    {
        if ($bid === 0) {
            return [];
        }
        [$ib, $cb] = $this->lookup($this->bbt, $bid, false) ?? throw new RuntimeException('This data file is damaged (a block is missing).');
        $raw = $this->read($ib, $cb);
        if (($bid & 2) === 0) {                                     // a data block
            $totalBytes += strlen($raw);
            if ($totalBytes > 64 * 1024 * 1024) {
                throw new RuntimeException('This data file contains an item larger than 64 MB.');
            }
            return [$this->permute ? strtr($raw, $this->from, $this->to) : $raw];
        }
        if (strlen($raw) < 8) {
            throw new RuntimeException('This data file is damaged (a list of blocks is too short).');
        }
        $h = unpack('Ctype/Clevel/vcount', $raw);                    // XBLOCK or XXBLOCK: a list of blocks
        if ($h['type'] !== 1 || $depth > 2 || 8 + 8 * $h['count'] > strlen($raw)) {
            throw new RuntimeException('This data file is damaged (a list of blocks cannot be read).');
        }
        $out = [];
        for ($i = 0; $i < $h['count']; $i++) {
            array_push($out, ...$this->blocks(unpack('P', $raw, 8 + 8 * $i)[1], $depth + 1, $totalBytes));
        }
        return $out;
    }

    /** A node's subnodes: [nid => [bidData, bidSub]]. */
    private function subnodes(int $bid, int $depth = 0): array
    {
        if ($bid === 0) {
            return [];
        }
        [$ib, $cb] = $this->lookup($this->bbt, $bid, false) ?? throw new RuntimeException('This data file is damaged (a block is missing).');
        $raw = $this->read($ib, $cb);
        if (strlen($raw) < 8) {
            throw new RuntimeException('This data file is damaged (a list of subnodes is too short).');
        }
        $h = unpack('Ctype/Clevel/vcount', $raw);
        $stride = $h['level'] === 0 ? 24 : 16;
        if ($h['type'] !== 2 || $depth > 3 || 8 + $stride * $h['count'] > strlen($raw)) {
            throw new RuntimeException('This data file is damaged (a list of subnodes cannot be read).');
        }
        $out = [];
        for ($i = 0; $i < $h['count']; $i++) {
            if ($h['level'] === 0) {
                $e = unpack('Pnid/Pdata/Psub', $raw, 8 + 24 * $i);
                $out[$e['nid'] & 0xFFFFFFFF] = [$e['data'], $e['sub']];
            } else {
                $out += $this->subnodes(unpack('P', $raw, 8 + 16 * $i + 8)[1], $depth + 1);
            }
        }
        return $out;
    }

    /** A node of the file (from the node tree), or null. */
    public function node(int $nid): ?PstNode
    {
        $e = $this->lookup($this->nbt, $nid, true);
        return $e === null ? null : new PstNode($this, $e[0], $e[1]);
    }

    /** A subnode of a node, or null. */
    public function sub(PstNode $parent, int $nid): ?PstNode
    {
        $e = $parent->subs()[$nid] ?? null;
        return $e === null ? null : new PstNode($this, $e[0], $e[1]);
    }

    /** @internal for PstNode */
    public function load(int $bidData, int $bidSub, bool $data): array
    {
        return $data ? $this->blocks($bidData) : $this->subnodes($bidSub);
    }

    // --- Messaging -----------------------------------------------------------------------------

    /** The folders under the top of the archive (not search folders and the like): ['nid', 'path' => 'Inbox/Projects', 'count']. */
    public function folders(): array
    {
        $store = $this->node(self::NID_STORE);
        $entry = $store ? (new PstProperties($store->heap()))->binary(0x35E0) : null;   // PidTagIpmSubTreeEntryId
        $top = $entry !== null && strlen($entry) >= 24 ? unpack('V', $entry, 20)[1] : self::NID_ROOT;
        $out = [];
        $visited = [];
        $walk = function (int $nid, string $path, int $depth) use (&$walk, &$out, &$visited): void {
            if (isset($visited[$nid]) || $depth > 30) {
                return;
            }
            $visited[$nid] = true;
            $hierarchy = $this->node(($nid & ~0x1F) | 0x0D);
            if ($hierarchy === null) {
                return;
            }
            foreach ($hierarchy->heap()->table() as $row) {
                $child = $row->int(0x67F2);                                          // PidTagLtpRowId
                $folder = $child === null || isset($visited[$child]) ? null : $this->node($child);
                if ($folder === null) {
                    continue;
                }
                $props = new PstProperties($folder->heap());
                $rawName = $props->string(0x3001) ?? $row->string(0x3001) ?? '(folder)';
                $name = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', str_replace(['/', '[', ']'], ['∕', '(', ')'], $rawName)) ?? '(folder)';
                $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '') ?: '(folder)';
                $full = ltrim("$path/$name", '/');
                if (mb_strlen($full) > 220) {                                        // leave room for "Outlook archive/" within TITLE_MAX
                    $full = mb_substr($full, 0, 210) . '…' . substr(md5($full), 0, 8);
                }
                $out[] = ['nid' => $child, 'path' => $full, 'count' => $props->int(0x3602) ?? 0];   // PidTagContentCount
                $walk($child, $full, $depth + 1);
            }
        };
        $walk($top, '', 0);
        return $out;
    }

    /** The items in a folder (from its contents table): their nids. */
    public function messages(int $folder): array
    {
        $contents = $this->node(($folder & ~0x1F) | 0x0E);
        if ($contents === null) {
            return [];
        }
        return array_values(array_filter(array_map(fn(PstRow $r) => $r->int(0x67F2), $contents->heap()->table())));
    }

    /** An item's message class (IPM.Note for an e-mail), without reading the rest. */
    public function messageClass(int $nid): string
    {
        $node = $this->node($nid);
        return $node === null ? '' : ((new PstProperties($node->heap()))->string(0x001A) ?? 'IPM.Note');
    }

    /**
     * The archive's named properties with numbers (MS-PST 2.4.7): ["<set GUID bytes in hex>:<number>" => property id].
     * Outlook keeps most of an appointment in them: where, when, how it repeats.
     */
    public function named(): array
    {
        if ($this->named !== null) {
            return $this->named;
        }
        $this->named = [];
        $node = $this->node(self::NID_NAME_TO_ID_MAP);
        if ($node === null) {
            return $this->named;
        }
        $p = new PstProperties($node->heap());
        $guids = $p->binary(0x0002) ?? '';
        $entries = $p->binary(0x0003) ?? '';
        for ($at = 0; $at + 8 <= strlen($entries); $at += 8) {
            ['id' => $number, 'guid' => $g, 'index' => $index] = unpack('Vid/vguid/vindex', $entries, $at);
            if (($g & 1) === 1) {
                continue;                                                  // named by a string
            }
            $set = match ($g >> 1) {
                1 => self::PS_MAPI,
                2 => self::PS_PUBLIC_STRINGS,
                default => bin2hex(substr($guids, (($g >> 1) - 3) * 16, 16)),
            };
            $this->named["$set:$number"] = 0x8000 + $index;
        }
        return $this->named;
    }

    /**
     * A calendar item as OutlookCalendar::series() takes it (the calendar plugin): its subject, text, people and
     * place, when it starts and ends, whether it lasts all day, how it repeats and on which clock.
     */
    public function appointment(int $nid): array
    {
        $node = $this->node($nid) ?? throw new RuntimeException("This data file is damaged (item $nid is missing).");
        $p = new PstProperties($node->heap());
        $m = $this->message($nid, $node);
        $named = $this->named();
        $get = function (string $set, int $number, string $as) use ($p, $named): mixed {
            $id = $named["$set:$number"] ?? null;
            return $id === null ? null : $p->$as($id);
        };
        $a = self::PSETID_APPOINTMENT;
        $name = fn(?array $who): string => $who === null ? '' : (trim($who['name']) ?: $who['email']);
        return [
            'subject' => $m['subject'], 'body' => $m['text'], 'location' => $get($a, 0x8208, 'string') ?? '',
            'start' => $get($a, 0x820D, 'time') ?? $p->time(0x0060), 'end' => $get($a, 0x820E, 'time') ?? $p->time(0x0061),
            'allDay' => (bool) $get($a, 0x8215, 'int'),
            'recur' => $get($a, 0x8223, 'int') ? $get($a, 0x8216, 'binary') : null,
            'zone' => $get($a, 0x8233, 'binary'),
            'cancelled' => (($get($a, 0x8217, 'int') ?? 0) & 0x4) !== 0,          // asfCanceled
            'organizer' => in_array(strtolower($name($m['from'])), ['', 'unknown'], true) ? '' : $name($m['from']),
            'people' => array_values(array_filter(array_map($name, [...$m['to'], ...$m['cc']]))),
            'uid' => bin2hex($get(self::PSETID_MEETING, 0x23, 'binary') ?? $get(self::PSETID_MEETING, 0x03, 'binary') ?? $p->binary(0x300B) ?? ''),
        ];
    }

    /** A message in the shape of MailMessage::parse (plus class and embedded). */
    public function message(int $nid, ?PstNode $node = null, int $depth = 0): array
    {
        $node ??= $this->node($nid) ?? throw new RuntimeException("This data file is damaged (message $nid is missing).");
        $props = new PstProperties($node->heap());
        $props->codepage = OutlookMsg::codepage($props);
        $recipients = [];
        if ($table = $this->sub($node, self::NID_RECIPIENTS)) {
            $recipients = $table->heap()->table($props->codepage);
        }
        $attachments = [];
        if ($table = $this->sub($node, self::NID_ATTACHMENTS)) {
            foreach ($table->heap()->table($props->codepage) as $row) {
                $sub = ($id = $row->int(0x67F2)) === null ? null : $this->sub($node, $id);
                if ($sub === null) {
                    continue;
                }
                $a = new PstProperties($sub->heap(), $props->codepage);
                $inner = ($a->int(0x3705) === 5 && $depth < 3) ? $a->object(0x3701) : null;   // ATTACH_EMBEDDED_MSG: a message in a subnode
                $innerNode = $inner === null ? null : $this->sub($sub, $inner);
                $attachments[] = ['props' => $a, 'embedded' => $innerNode === null ? null : $this->message(0, $innerNode, $depth + 1)];
            }
        }
        return OutlookMsg::build($props, $recipients, $attachments);
    }
}

/** A node: its data blocks and its subnodes, read when first needed. */
final class PstNode
{
    private ?array $blocks = null;
    private ?array $subs = null;

    public function __construct(private Pst $pst, private int $bidData, private int $bidSub)
    {
    }

    public function blocks(): array
    {
        return $this->blocks ??= $this->pst->load($this->bidData, $this->bidSub, true);
    }

    public function subs(): array
    {
        return $this->subs ??= $this->pst->load($this->bidData, $this->bidSub, false);
    }

    public function heap(): PstHeap
    {
        return new PstHeap($this->pst, $this);
    }
}

/** A heap on a node (HN): small allocations found by HID, and the B-trees and tables built on them. */
final class PstHeap
{
    public int $client;
    public int $root;

    public function __construct(private Pst $pst, public PstNode $node)
    {
        $first = $node->blocks()[0] ?? '';
        if (strlen($first) < 12 || ord($first[2]) !== 0xEC) {
            throw new RuntimeException('This data file is damaged (a heap cannot be read).');
        }
        $this->client = ord($first[3]);                             // 0xBC property context, 0x7C table context
        $this->root = unpack('V', $first, 4)[1];
    }

    /** The bytes an HNID points to: an allocation on this heap (HID) or a subnode of its node (NID). */
    public function get(int $hnid): string
    {
        if ($hnid === 0) {
            return '';
        }
        if (($hnid & 0x1F) !== 0) {
            $sub = $this->pst->sub($this->node, $hnid);
            return $sub === null ? '' : implode('', $sub->blocks());
        }
        $block = $this->node->blocks()[$hnid >> 16] ?? null;
        $i = ($hnid & 0xFFFF) >> 5;
        if ($block === null || strlen($block) < 4) {
            throw new RuntimeException('This data file is damaged (a heap block is missing).');
        }
        $map = unpack('v', $block, 0)[1];
        if ($map + 4 > strlen($block) || $i < 1 || $i > unpack('v', $block, $map)[1] || $map + 2 + 2 * $i + 4 > strlen($block)) {
            throw new RuntimeException('This data file is damaged (a heap allocation is missing).');
        }
        ['start' => $start, 'end' => $end] = unpack('vstart/vend', $block, $map + 2 + 2 * $i);
        return substr($block, $start, max(0, $end - $start));
    }

    /** The records of the B-tree on this heap at $hid: [key bytes => data bytes]. */
    public function bth(int $hid): array
    {
        $h = $this->get($hid);
        if (strlen($h) < 8 || ord($h[0]) !== 0xB5) {
            throw new RuntimeException('This data file is damaged (a B-tree on a heap cannot be read).');
        }
        ['key' => $key, 'data' => $data, 'levels' => $levels, 'root' => $root] = unpack('Ctype/Ckey/Cdata/Clevels/Vroot', $h);
        if ($levels > 16) {
            throw new RuntimeException('This data file is damaged (a B-tree is too deep).');
        }
        $seen = [];
        return $this->records($root, $key, $data, $levels, $seen);
    }

    private function records(int $hid, int $key, int $data, int $level, array &$seen): array
    {
        if ($hid === 0 || isset($seen[$hid])) {
            return [];
        }
        $seen[$hid] = true;
        $out = [];
        $bytes = $this->get($hid);
        $size = $level > 0 ? $key + 4 : $key + $data;
        for ($o = 0; $size > 0 && $o + $size <= strlen($bytes); $o += $size) {
            if ($level > 0) {
                $out += $this->records(unpack('V', $bytes, $o + $key)[1], $key, $data, $level - 1, $seen);
            } else {
                $out[substr($bytes, $o, $key)] = substr($bytes, $o + $key, $data);
            }
        }
        return $out;
    }

    /** The rows of the table context on this heap. @return list<PstRow> */
    public function table(?int $codepage = null): array
    {
        if ($this->client !== 0x7C) {
            throw new RuntimeException('This data file is damaged (a table cannot be read).');
        }
        $info = $this->get($this->root);
        if (strlen($info) < 22) {
            throw new RuntimeException('This data file is damaged (a table header is too short).');
        }
        $h = unpack('Ctype/Ccols/v4ib/VrowIndex/Vrows', $info);
        if (22 + 8 * $h['cols'] > strlen($info)) {
            throw new RuntimeException('This data file is damaged (table columns are cut short).');
        }
        $columns = [];
        for ($i = 0; $i < $h['cols']; $i++) {
            $columns[] = unpack('Vtag/vat/Csize/Cbit', $info, 22 + 8 * $i);
        }
        $size = $h['ib4'];                                          // a row's size; the cell-exists bits start at ib3
        if ($h['rows'] === 0 || $size === 0) {
            return [];
        }
        $indexEntries = $this->bth($h['rowIndex']);                 // dwRowID => dwRowIndex (4-byte LE)
        if ($indexEntries === []) {
            return [];
        }
        $blocks = ($h['rows'] & 0x1F) === 0 ? [$this->get($h['rows'])] : ($this->pst->sub($this->node, $h['rows'])?->blocks() ?? []);
        if ($blocks === []) {
            return [];
        }
        // MS-PST 2.3.4.4.1: each block holds floor(blockLen / rowSize) rows; rows never span two blocks.
        // Map each physical row slot index to its [blockIndex, byteOffset].
        $slotMap = [];
        foreach ($blocks as $bi => $block) {
            $perBlock = intdiv(strlen($block), $size);
            for ($s = 0; $s < $perBlock; $s++) {
                $slotMap[] = [$bi, $s * $size];
            }
        }
        $indices = [];
        foreach ($indexEntries as $val) {
            if (strlen($val) >= 4) {
                $indices[] = unpack('V', $val)[1];
            }
        }
        sort($indices);
        $rows = [];
        foreach ($indices as $rowIdx) {
            if (!isset($slotMap[$rowIdx])) {
                continue;
            }
            [$bi, $offset] = $slotMap[$rowIdx];
            $rows[] = new PstRow($this, $columns, substr($blocks[$bi], $offset, $size), $h['ib3'], $codepage);
        }
        return $rows;
    }
}

/** One item's properties (a property context). */
final class PstProperties implements MessageProperties
{
    /** @var array<int, array{int, int}> property id => [type, value or HNID] */
    private array $props = [];

    public function __construct(private PstHeap $heap, public ?int $codepage = null)
    {
        if ($heap->client !== 0xBC) {
            throw new RuntimeException('This data file is damaged (an item\'s properties cannot be read).');
        }
        foreach ($heap->bth($heap->root) as $key => $data) {
            if (strlen($key) === 2 && strlen($data) === 6) {
                ['type' => $type, 'value' => $value] = unpack('vtype/Vvalue', $data);
                $this->props[unpack('v', $key)[1]] = [$type, $value];
            }
        }
    }

    public function string(int $id): ?string
    {
        [$type, $hnid] = $this->props[$id] ?? [0, 0];
        return match ($type) {
            0x001F => rtrim(mb_convert_encoding($this->heap->get($hnid), 'UTF-8', 'UTF-16LE'), "\0"),
            0x001E => rtrim(OutlookMsg::utf8($this->heap->get($hnid), $this->codepage), "\0"),
            default => null,
        };
    }

    public function binary(int $id): ?string
    {
        [$type, $hnid] = $this->props[$id] ?? [0, 0];
        return $type === 0x0102 ? $this->heap->get($hnid) : null;
    }

    public function int(int $id): ?int
    {
        [$type, $value] = $this->props[$id] ?? [0, 0];
        return match ($type) {
            0x0003 => $value,
            0x0002 => $value & 0xFFFF,
            0x000B => $value & 0xFF,
            default => null,
        };
    }

    public function time(int $id): ?DateTimeImmutable
    {
        [$type, $hnid] = $this->props[$id] ?? [0, 0];
        return $type === 0x0040 ? pst_time($this->heap->get($hnid)) : null;
    }

    /** The subnode a PT_OBJECT property points to (an attached message), or null. */
    public function object(int $id): ?int
    {
        [$type, $hnid] = $this->props[$id] ?? [0, 0];
        $v = $type === 0x000D ? $this->heap->get($hnid) : '';
        return strlen($v) >= 4 ? unpack('V', $v)[1] : null;
    }
}

/** One row of a table context; its cells read as properties. */
final class PstRow implements MessageProperties
{
    private array $cells = [];

    public function __construct(private PstHeap $heap, array $columns, string $row, int $bits, private ?int $codepage)
    {
        foreach ($columns as $c) {
            $byte = $bits + ($c['bit'] >> 3);
            if ($byte < strlen($row) && (ord($row[$byte]) >> (7 - ($c['bit'] & 7)) & 1) === 1) {
                $this->cells[$c['tag'] >> 16] = [$c['tag'] & 0xFFFF, substr($row, $c['at'], $c['size'])];
            }
        }
    }

    public function string(int $id): ?string
    {
        [$type, $raw] = $this->cells[$id] ?? [0, ''];
        if (($type !== 0x001F && $type !== 0x001E) || strlen($raw) !== 4) {
            return null;
        }
        $bytes = $this->heap->get(unpack('V', $raw)[1]);
        return rtrim($type === 0x001F ? mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE') : OutlookMsg::utf8($bytes, $this->codepage), "\0");
    }

    public function binary(int $id): ?string
    {
        [$type, $raw] = $this->cells[$id] ?? [0, ''];
        return $type === 0x0102 && strlen($raw) === 4 ? $this->heap->get(unpack('V', $raw)[1]) : null;
    }

    public function int(int $id): ?int
    {
        [$type, $raw] = $this->cells[$id] ?? [0, ''];
        if (!in_array($type, [0x0002, 0x0003, 0x000B], true) || $raw === '') {
            return null;
        }
        return unpack(['1' => 'C', '2' => 'v', '4' => 'V'][strlen($raw)] ?? 'V', str_pad($raw, 4, "\0"))[1];
    }

    public function time(int $id): ?DateTimeImmutable
    {
        [$type, $raw] = $this->cells[$id] ?? [0, ''];
        return $type === 0x0040 ? pst_time($raw) : null;
    }
}

/** A FILETIME (100 ns since 1601, UTC) on this server's clock, or null. */
function pst_time(string $bytes): ?DateTimeImmutable
{
    if (strlen($bytes) !== 8 || ($ticks = unpack('P', $bytes)[1]) <= 0) {
        return null;
    }
    return (new DateTimeImmutable('@' . (intdiv($ticks, 10_000_000) - 11_644_473_600)))->setTimezone(new DateTimeZone(date_default_timezone_get()));
}
