<?php

namespace App\Release;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Unit;
use RuntimeException;

/** 照二维码那一步留下的清单画图片，一次 500 张算一份，中断了从没画完的那一份接着画。这里不查库。 */
class ExportQrImages
{
    protected int $size = 500;

    public function run(Job $job): void
    {
        $file = $job->path('work/qrcodes/u-00001/codes.ndjson');
        $job->each('qrimages', function () use ($job, $file): array {
            if (! is_file($job->path('work/qrcodes/done.json'))) {
                throw new RuntimeException('export: qr list not ready');
            }
            $n = 0;
            if (is_file($file)) {
                foreach (Fs::lines($file) as $_) {
                    $n++;
                }
            }

            return $n === 0 ? [] : array_map(fn (int $i): array => ['from' => $i * $this->size], range(0, intdiv($n - 1, $this->size)));
        }, fn (array $u, Unit $out) => $this->draw($job, $file, $u['from'], $out));
    }

    private function draw(Job $job, string $file, int $from, Unit $out): void
    {
        $o = new QROptions(['version' => QRCode::VERSION_AUTO, 'eccLevel' => EccLevel::M, 'outputType' => QROutputInterface::GDIMAGE_PNG, 'outputBase64' => false, 'scale' => 10, 'addQuietzone' => true, 'quietzoneSize' => 4, 'imageTransparent' => false]);
        $i = $n = 0;
        foreach (Fs::lines($file) as $x) {
            if ($i++ < $from) {
                continue;
            }
            if ($n >= $this->size) {
                break;
            }
            $h = Fs::open($out->file($x['path']), 'wb');
            Fs::write($h, (new QRCode($o))->render($x['url']));
            Fs::close($h);
            if (++$n % 50 === 0) {
                $job->pace();
            }
        }
        $out->add('qrimages', $n);
    }
}
