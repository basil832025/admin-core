<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SmsIpDirectory
{
    public function path(): string
    {
        return storage_path('app/private/ip2asn-combined.tsv');
    }

    public function available(): bool
    {
        return is_readable($this->path()) && filesize($this->path()) > 0;
    }

    public function update(): void
    {
        $path = $this->path();
        File::ensureDirectoryExists(dirname($path));
        $tmp = tempnam(dirname($path), 'asn');
        try {
            Http::timeout(120)->sink($tmp.'.gz')
                ->get('https://iptoasn.com/data/ip2asn-combined.tsv.gz')->throw();
            $input = gzopen($tmp.'.gz', 'rb');
            $output = fopen($tmp, 'wb');
            try {
                $size = stream_copy_to_stream($input, $output, 256 * 1024 * 1024);
                if ($size < 1000000 || ! feof($input) || ! fflush($output)) {
                    throw new RuntimeException('Incomplete IPtoASN file');
                }
            } finally {
                fclose($output);
                gzclose($input);
            }
            if (! self::lookup('1.1.1.1', $tmp) || ! self::lookup('2606:4700:4700::1111', $tmp)) {
                throw new RuntimeException('Invalid IPtoASN file');
            }
            rename($tmp, $path);
        } finally {
            File::delete([$tmp, $tmp.'.gz']);
        }
    }

    // IPtoASN sorts ranges by address family, then by network byte order.
    public static function lookup(?string $ip, ?string $path = null): ?array
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        $path ??= app(self::class)->path();
        if (! is_readable($path)) {
            return null;
        }
        $target = inet_pton($ip);
        $file = fopen($path, 'rb');
        try {
            $lo = 0;
            $hi = fstat($file)['size'];
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                // Read the preceding newline when the midpoint is already a row boundary.
                fseek($file, $mid === $lo ? $lo : $mid - 1);
                if ($mid !== $lo) {
                    fgets($file); // Skip the partial line.
                }
                if (ftell($file) >= $hi) {
                    $hi = $mid;
                    continue;
                }
                $row = explode("\t", trim((string) fgets($file)), 5);
                if (count($row) !== 5 || ! ($start = inet_pton($row[0])) || ! ($end = inet_pton($row[1]))) {
                    return null;
                }
                $family = strlen($target) <=> strlen($start);
                if ($family < 0 || (! $family && strcmp($target, $start) < 0)) {
                    $hi = $mid;
                } elseif ($family > 0 || strcmp($target, $end) > 0) {
                    $lo = ftell($file);
                } else {
                    return $row[2] === '0' ? null : ['country' => $row[3], 'network' => "AS{$row[2]} · {$row[4]}"];
                }
            }
            return null;
        } finally {
            fclose($file);
        }
    }
}
