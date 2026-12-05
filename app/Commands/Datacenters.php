<?php

namespace App\Commands;

use App\Libraries\Drop;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use RuntimeException;

/**
 * Loads the IP ranges of hosting and VPN networks, so claims from them never get a lucky drop. Run weekly from cron.
 * IP -> network (ASN): iptoasn.com (public domain). Which networks are hosting/VPN: brianhama/bad-asn-list, plus EXTRA.
 * Everything is checked locally: no visitor IP leaves the server.
 */
class Datacenters extends BaseCommand
{
    protected $group       = 'ErgoDrop';
    protected $name        = 'ergodrop:datacenters';
    protected $description = 'Download the IP ranges of hosting/VPN networks (no lucky drops from there).';

    private const IP2ASN  = 'https://iptoasn.com/data/ip2asn-combined.tsv.gz';
    private const BAD_ASN = 'https://raw.githubusercontent.com/brianhama/bad-asn-list/master/bad-asn-list.csv';
    // big clouds and VPN hosts missing from bad-asn-list: Google Cloud (US, Asia), Oracle Cloud, Tencent, PacketHub
    // (NordVPN), IP Volume, Contabo Inc., Unified Layer
    private const EXTRA = [396982, 139070, 31898, 132203, 136787, 202425, 40021, 46606];

    public function run(array $params)
    {
        try {
            $asns = self::asns(self::fetch(self::BAD_ASN));
            if (count($asns) < 100) throw new RuntimeException('the bad-asn-list looks broken (' . count($asns) . ' networks): kept the old ranges');
            $tsv = gzdecode(self::fetch(self::IP2ASN)) ?: throw new RuntimeException('ip2asn: not a gzip file');
            $ranges = iterator_to_array(self::ranges(explode("\n", $tsv), $asns), false);
            if (count($ranges) < 1000) throw new RuntimeException('ip2asn looks broken (' . count($ranges) . ' ranges): kept the old ranges');
            $n = Drop::fromEnv()->loadDatacenters($ranges);
            CLI::write(sprintf('%d IP ranges of %d hosting/VPN networks loaded', $n, count($asns)));
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());
            return EXIT_ERROR;
        }
        return EXIT_SUCCESS;
    }

    /** ASNs of bad-asn-list.csv ("ASN,Entity" lines) plus EXTRA, as a set. */
    public static function asns(string $csv): array
    {
        preg_match_all('/^(\d+),/m', $csv, $m);
        return array_fill_keys([...array_map('intval', $m[1]), ...self::EXTRA], true);
    }

    /** The [first IP, last IP] ranges of ip2asn TSV lines ("first\tlast\tASN\tcountry\tname") whose ASN is in $asns. */
    public static function ranges(iterable $lines, array $asns): \Generator
    {
        foreach ($lines as $line) {
            $f = explode("\t", $line, 4);
            if (count($f) === 4 && isset($asns[(int) $f[2]])) yield [$f[0], $f[1]];
        }
    }

    private static function fetch(string $url): string
    {
        $ctx = stream_context_create(['http' => ['timeout' => 60, 'user_agent' => 'ergodrop']]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false || $body === '') throw new RuntimeException("cannot download $url");
        return $body;
    }
}
