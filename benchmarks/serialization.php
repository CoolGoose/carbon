<?php

declare(strict_types=1);

/**
 * This file is part of the Carbon package.
 *
 * (c) Brian Nesbitt <brian@nesbot.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

// docker build -t carbon-perf-php:8.6 -f benchmarks/serialization.Dockerfile .
// docker run --rm -v "$PWD:/app" carbon-perf-php:8.6 composer install --no-interaction
// docker run --rm -v "$PWD:/app" carbon-perf-php:8.6 php -d opcache.enable_cli=1 benchmarks/serialization.php
require __DIR__.'/../vendor/autoload.php';

final class NativeJsonDate extends DateTimeImmutable implements JsonSerializable
{
    public function jsonSerialize(): string
    {
        return $this->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}

$options = getopt('', ['iterations:', 'rounds:', 'timezone:']);
$iterations = filter_var($options['iterations'] ?? 1000, FILTER_VALIDATE_INT);
$rounds = filter_var($options['rounds'] ?? 7, FILTER_VALIDATE_INT);

if ($iterations === false || $iterations < 1 || $rounds === false || $rounds < 1) {
    throw new InvalidArgumentException('Iterations and rounds must be positive integers.');
}

$utc = new DateTimeZone('UTC');
$sourceTimezone = new DateTimeZone($options['timezone'] ?? 'UTC');
$format = 'Y-m-d\TH:i:s.u\Z';
$nativeFormat = static fn (DateTimeImmutable $date): string => $date->setTimezone($utc)->format($format);
$carbonFormat = static fn (CarbonInterface $date): string => $date->avoidMutation()->utc()->rawFormat($format);

// Check equivalent wire output and non-mutation before timing the normal-year fast path.
foreach ([
    ['2026-11-17 12:34:56.123456', 'UTC'],
    ['2026-07-01 12:34:56.000001', 'America/Toronto'],
    ['2026-11-01 01:30:00.999999', 'America/Toronto'],
    ['2026-01-01 00:15:00.000000', 'Asia/Kathmandu'],
] as [$time, $timezone]) {
    $native = new NativeJsonDate($time, new DateTimeZone($timezone));

    foreach ([Carbon::class, CarbonImmutable::class] as $class) {
        $date = new $class($time, $timezone);
        $before = $date->rawFormat('Y-m-d H:i:s.u e');
        $expected = $nativeFormat($native);

        foreach (['en', 'fr', 'ar'] as $locale) {
            $date->locale($locale);

            if ($date->toJSON() !== $expected || $carbonFormat($date) !== $expected
                || json_encode($date, JSON_THROW_ON_ERROR) !== json_encode($native, JSON_THROW_ON_ERROR)
                || $date->rawFormat('Y-m-d H:i:s.u e') !== $before) {
                throw new RuntimeException('Serialization equivalence or non-mutation check failed.');
            }
        }
    }
}

$mapDates = static function (array $rows, callable $serialize): array {
    foreach ($rows as &$row) {
        $row['created_at'] = $serialize($row['created_at']);
        $row['updated_at'] = $serialize($row['updated_at']);
        $row['author']['created_at'] = $serialize($row['author']['created_at']);
        $row['author']['updated_at'] = $serialize($row['author']['updated_at']);
    }

    return $rows;
};

$carbonRows = [];
$immutableRows = [];
$nativeRows = [];
$rawCarbonRows = [];

// Construct distinct dates outside the timed region: no parsing, hydration, DB, or HTTP.
for ($id = 1; $id <= 50; $id++) {
    $row = [
        'id' => $id,
        'text' => "Benchmark chirp $id",
        'author_id' => ($id - 1) % 10 + 1,
        'created_at' => \sprintf('2026-11-17 12:34:%02d.123456', $id % 60),
        'updated_at' => \sprintf('2026-11-18 13:35:%02d.654321', $id % 60),
        'author' => [
            'id' => ($id - 1) % 10 + 1,
            'username' => 'benchmark-author',
            'created_at' => '2026-11-01 00:00:00.000000',
            'updated_at' => '2026-11-02 00:00:00.000000',
        ],
    ];
    $carbonRows[] = $mapDates([$row], static fn (string $time): Carbon => new Carbon($time, $sourceTimezone))[0];
    $immutableRows[] = $mapDates([$row], static fn (string $time): CarbonImmutable => new CarbonImmutable($time, $sourceTimezone))[0];
    $nativeRows[] = $mapDates([$row], static fn (string $time): NativeJsonDate => new NativeJsonDate($time, $sourceTimezone))[0];
    $rawCarbonRows[] = $mapDates([$row], static fn (string $time): Carbon => (new Carbon($time, $sourceTimezone))->settings([
        'toJsonFormat' => $carbonFormat,
    ]))[0];
}

$stringRows = $mapDates($nativeRows, $nativeFormat);
$encode = static fn (array $rows): string => json_encode(['data' => $rows], JSON_THROW_ON_ERROR);
$toJson = static fn (CarbonInterface $date): ?string => $date->toJSON();
$date = $carbonRows[0]['created_at'];
$nativeDate = $nativeRows[0]['created_at'];
$isoDate = $date->avoidMutation()->utc();
$nativeUtcDate = $nativeDate->setTimezone($utc);

$scalarCases = [
    'Carbon::toJSON' => static fn (): ?string => $date->toJSON(),
    'CarbonImmutable::toJSON' => static fn (): ?string => $immutableRows[0]['created_at']->toJSON(),
    'Carbon::jsonSerialize' => static fn (): mixed => $date->jsonSerialize(),
    'Carbon native-format candidate' => static fn (): string => $carbonFormat($date),
    'Native UTC + format' => static fn (): string => $nativeFormat($nativeDate),
    'Carbon isoFormat only (already UTC)' => static fn (): string => $isoDate->isoFormat('YYYY-MM-DD[T]HH:mm:ss.SSSSSS[Z]'),
    'Carbon rawFormat only (already UTC)' => static fn (): string => $isoDate->rawFormat($format),
    'Native format only (already UTC)' => static fn (): string => $nativeUtcDate->format($format),
];
$feedCases = [
    'Carbon map toJSON + encode' => static fn (): string => $encode($mapDates($carbonRows, $toJson)),
    'CarbonImmutable map toJSON + encode' => static fn (): string => $encode($mapDates($immutableRows, $toJson)),
    'Native map UTC + format + encode' => static fn (): string => $encode($mapDates($nativeRows, $nativeFormat)),
    'Carbon objects + encode' => static fn (): string => $encode($carbonRows),
    'Native JsonSerializable objects + encode' => static fn (): string => $encode($nativeRows),
    'Carbon native-format serializer + encode' => static fn (): string => $encode($rawCarbonRows),
    'Preformatted strings + encode (lower bound)' => static fn (): string => $encode($stringRows),
];

foreach ([$scalarCases, $feedCases] as $cases) {
    $expected = reset($cases)();

    foreach ($cases as $name => $run) {
        if ($run() !== $expected) {
            throw new RuntimeException("Mismatched output: $name");
        }
    }
}

printf(
    "PHP %s (%s), %s, mbstring=%s, OPcache CLI=%s, JIT=%s\n",
    PHP_VERSION,
    PHP_ZTS ? 'ZTS' : 'NTS',
    php_uname('m'),
    \extension_loaded('mbstring') ? 'native' : 'polyfill',
    \ini_get('opcache.enable_cli') ?: '0',
    \ini_get('opcache.jit') ?: 'disabled',
);
printf("Output equality checked. %d iterations x %d rounds; warmed, rotating case order.\n", $iterations, $rounds);
printf("Source timezone: %s; wire output: UTC with six fractional digits.\n", $sourceTimezone->getName());
echo "Dates preconstructed; native JSON wrapper produces Carbon's string shape, not DateTime's default object.\n";
echo "Native-format candidates cover ordinary years only; not a production replacement for Carbon's full contract.\n";

foreach (['Single date' => $scalarCases, '50-item feed / 200 dates' => $feedCases] as $title => $cases) {
    $samples = [];
    $names = array_keys($cases);

    foreach ($cases as $run) {
        for ($i = 0; $i < 50; $i++) {
            $run();
        }
    }

    for ($round = 0; $round < $rounds; $round++) {
        foreach ($names as $index => $_) {
            $name = $names[($index + $round) % \count($names)];
            $run = $cases[$name];
            $start = hrtime(true);

            for ($i = 0; $i < $iterations; $i++) {
                $run();
            }

            $samples[$name][] = (hrtime(true) - $start) / $iterations / 1000;
        }
    }

    echo "\n$title (microseconds per operation; not HTTP throughput)\n";
    printf("%-47s %10s %10s %10s %10s\n", 'Case', 'Median', 'Min', 'Max', 'vs Carbon');
    $baseline = $samples[$names[0]];
    sort($baseline);
    $median = static fn (array $values): float => ($values[intdiv(\count($values) - 1, 2)] + $values[intdiv(\count($values), 2)]) / 2;
    $baselineMedian = $median($baseline);

    foreach ($names as $name) {
        $values = $samples[$name];
        sort($values);
        $value = $median($values);
        printf("%-47s %10.3f %10.3f %10.3f %9.2fx\n", $name, $value, min($values), max($values), $baselineMedian / $value);
    }
}
