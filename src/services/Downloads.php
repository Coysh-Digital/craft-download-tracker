<?php
/**
 * Download Tracker plugin for Craft CMS 4.x & 5.x
 *
 * @link      https://coysh.digital
 * @copyright Copyright (c) Coysh Digital
 */

namespace coyshdigital\downloadtracker\services;

use Craft;
use coyshdigital\downloadtracker\events\DownloadEvent;
use coyshdigital\downloadtracker\helpers\RequestSignals;
use coyshdigital\downloadtracker\Plugin;
use coyshdigital\downloadtracker\records\CountRecord;
use coyshdigital\downloadtracker\records\DailyRecord;
use craft\db\Query;
use craft\elements\Asset;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use yii\base\Component;
use yii\db\Expression;

/**
 * Downloads service - resolves a file's identity and maintains its atomic
 * download counter plus a bounded per-day rollup.
 *
 * The counter is a single row per file (`{{%downloadtracker_counts}}`) updated
 * with an atomic `INSERT … ON DUPLICATE KEY UPDATE`, so concurrent downloads
 * never race and the table never grows per-event - the fix for Link Vault-style
 * element/row-per-download bloat.
 *
 * @author Coysh Digital
 * @since 1.0.0
 */
class Downloads extends Component
{
    // Constants
    // =========================================================================

    /**
     * @var string Fired before a download is counted; cancelable.
     */
    public const EVENT_BEFORE_TRACK_DOWNLOAD = 'beforeTrackDownload';

    /**
     * @var string Source type for a Craft asset.
     */
    public const SOURCE_ASSET = 'asset';

    /**
     * @var string Source type for a server file path.
     */
    public const SOURCE_PATH = 'path';

    /**
     * @var string Source type for a URL (local or remote).
     */
    public const SOURCE_URL = 'url';

    // Private Properties
    // =========================================================================

    /**
     * @var string[]|null Cached list of the installation's site hostnames.
     */
    private ?array $_siteHosts = null;

    /**
     * @var array<int, string>|null Cached map of volume ID => public URL path.
     */
    private ?array $_volumeUrlPaths = null;

    // Public Methods
    // =========================================================================

    /**
     * Records one download of the given file.
     *
     * @param Asset|int|string $file An asset, an asset ID, or a URL/path string.
     * @param array<string, mixed> $meta Reserved for future metadata.
     * @param bool $downloadFlag Whether the client flagged this as a forced download.
     * @param bool $isCrawler Whether the hit came from a crawler. Crawler hits count
     *   toward the total like any other, and additionally toward `crawlerCount`,
     *   which makes `count - crawlerCount` the human total.
     * @param string|null $fingerprint The requesting client's fingerprint (see
     *   {@see RequestSignals::fingerprint()}). When given, a repeat hit on the
     *   same file from the same client within the duplicate window is treated as
     *   part of the download already counted, and not counted again. Pass null
     *   from anywhere without a client to fingerprint - the console, an import -
     *   and every call counts.
     * @return bool Whether a download was counted.
     * @throws \yii\db\Exception if the upsert fails.
     */
    public function increment(
        Asset|int|string $file,
        array $meta = [],
        bool $downloadFlag = false,
        bool $isCrawler = false,
        ?string $fingerprint = null,
    ): bool {
        $identity = $this->resolveIdentity($file, $downloadFlag);

        if ($identity === null) {
            return false;
        }

        // Before the event, so handlers see each download once, not every request
        // it was made of.
        if ($fingerprint !== null && $this->isDuplicateHit($identity['downloadKey'], $fingerprint)) {
            return false;
        }

        $event = new DownloadEvent([
            'downloadKey' => $identity['downloadKey'],
            'assetId' => $identity['assetId'],
            'asset' => $identity['asset'],
            'sourceType' => $identity['sourceType'],
            'filename' => $identity['filename'],
            'isCrawler' => $isCrawler,
        ]);
        $this->trigger(self::EVENT_BEFORE_TRACK_DOWNLOAD, $event);

        if (!$event->isValid) {
            return false;
        }

        $db = Craft::$app->getDb();
        $nowDate = DateTimeHelper::currentUTCDateTime();
        $now = Db::prepareDateForDb($nowDate);
        $today = $nowDate->format('Y-m-d');

        // `count` is the total, so it bumps for everyone; `crawlerCount` only for
        // crawlers. Adding the key only when it's needed keeps the SQL on the
        // common path byte-for-byte what it always was.
        $countsUpdate = [
            'count' => new Expression('[[count]] + 1'),
            // This tracks when `count` last moved, so a crawler hit bumps it too.
            'lastDownloaded' => $now,
            'dateUpdated' => $now,
            'assetId' => $identity['assetId'],
            'filename' => $identity['filename'],
        ];

        if ($isCrawler) {
            $countsUpdate['crawlerCount'] = new Expression('[[crawlerCount]] + 1');
        }

        // The running total: one row per file, incremented atomically.
        $db->createCommand()->upsert(
            CountRecord::tableName(),
            [
                'downloadKey' => $identity['downloadKey'],
                'assetId' => $identity['assetId'],
                'sourceType' => $identity['sourceType'],
                'source' => $identity['source'],
                'filename' => $identity['filename'],
                'count' => 1,
                'crawlerCount' => $isCrawler ? 1 : 0,
                'lastDownloaded' => $now,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ],
            $countsUpdate,
        )->execute();

        $dailyUpdate = [
            'count' => new Expression('[[count]] + 1'),
            'dateUpdated' => $now,
        ];

        if ($isCrawler) {
            $dailyUpdate['crawlerCount'] = new Expression('[[crawlerCount]] + 1');
        }

        // The per-day rollup: one row per file per day, incremented atomically.
        $db->createCommand()->upsert(
            DailyRecord::tableName(),
            [
                'downloadKey' => $identity['downloadKey'],
                'date' => $today,
                'count' => 1,
                'crawlerCount' => $isCrawler ? 1 : 0,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ],
            $dailyUpdate,
        )->execute();

        return true;
    }

    /**
     * Returns whether a hit on a file is a repeat from the same client within the
     * duplicate window - and, if it isn't, opens the window for that pair.
     *
     * One download reaches the plugin as several requests more often than not:
     * a browser's PDF viewer pulls pages with Range requests, a download manager
     * opens many connections, a person double-clicks, a beacon is retried. The
     * window folds those back into one. It lives in Craft's cache under a key
     * derived from the fingerprint and the file, expiring with the window, so it
     * costs no database rows and keeps nothing about the visitor.
     *
     * @param string $downloadKey The file's canonical identity.
     * @param string $fingerprint The client fingerprint.
     * @return bool
     * @since 1.6.0
     */
    public function isDuplicateHit(string $downloadKey, string $fingerprint): bool
    {
        $window = Plugin::getInstance()->getSettings()->dedupeWindow;

        if ($window <= 0) {
            return false;
        }

        $key = 'downloadtracker:hit:' . sha1($fingerprint . '|' . $downloadKey);

        // add() only writes when the key is absent, so the first request through
        // opens the window and every later one within it reads as a duplicate.
        return !Craft::$app->getCache()->add($key, 1, $window);
    }

    /**
     * Returns the running total for a file, or 0 if it's never been downloaded.
     *
     * @param Asset|int|string $file
     * @return int
     */
    public function getTotal(Asset|int|string $file): int
    {
        $record = $this->getCountRecord($file);

        return $record ? (int)$record->count : 0;
    }

    /**
     * Returns the human download total for a file: everything bar the crawlers.
     *
     * @param Asset|int|string $file
     * @return int
     */
    public function getUserTotal(Asset|int|string $file): int
    {
        $record = $this->getCountRecord($file);

        return $record ? max(0, (int)$record->count - (int)$record->crawlerCount) : 0;
    }

    /**
     * Returns the crawler download total for a file.
     *
     * @param Asset|int|string $file
     * @return int
     */
    public function getCrawlerTotal(Asset|int|string $file): int
    {
        $record = $this->getCountRecord($file);

        return $record ? (int)$record->crawlerCount : 0;
    }

    /**
     * Returns the counter record for a file, if one exists.
     *
     * @param Asset|int|string $file
     * @return CountRecord|null
     */
    public function getCountRecord(Asset|int|string $file): ?CountRecord
    {
        $identity = $this->resolveIdentity($file);

        if ($identity === null) {
            return null;
        }

        return CountRecord::findOne(['downloadKey' => $identity['downloadKey']]);
    }

    /**
     * Returns the counter record with the given ID, if one exists.
     *
     * @param int $id
     * @return CountRecord|null
     */
    public function getCountRecordById(int $id): ?CountRecord
    {
        return CountRecord::findOne($id);
    }

    /**
     * Returns a file's day-by-day history between two dates, one entry per day.
     *
     * Days with no rollup row come back as zeroes, so callers get an unbroken
     * series and never have to reason about the gaps.
     *
     * @param string $downloadKey
     * @param string $dateFrom A `Y-m-d` date.
     * @param string $dateTo A `Y-m-d` date.
     * @return array<int, array{date: string, count: int, userCount: int, crawlerCount: int}>
     */
    public function dailySeries(string $downloadKey, string $dateFrom, string $dateTo): array
    {
        $rows = (new Query())
            ->select(['date', 'count', 'crawlerCount'])
            ->from(DailyRecord::tableName())
            ->where(['downloadKey' => $downloadKey])
            ->andWhere(['>=', 'date', $dateFrom])
            ->andWhere(['<=', 'date', $dateTo])
            ->all();

        // Key on the date alone: what a driver hands back for a DATE column isn't
        // guaranteed to be bare `Y-m-d`.
        $byDate = [];
        foreach ($rows as $row) {
            $byDate[substr((string)$row['date'], 0, 10)] = $row;
        }

        $series = [];
        $period = new \DatePeriod(
            new \DateTimeImmutable($dateFrom),
            new \DateInterval('P1D'),
            (new \DateTimeImmutable($dateTo))->modify('+1 day'),
        );

        foreach ($period as $day) {
            $date = $day->format('Y-m-d');
            $count = (int)($byDate[$date]['count'] ?? 0);
            $crawlerCount = (int)($byDate[$date]['crawlerCount'] ?? 0);

            $series[] = [
                'date' => $date,
                'count' => $count,
                'crawlerCount' => $crawlerCount,
                'userCount' => max(0, $count - $crawlerCount),
            ];
        }

        return $series;
    }

    /**
     * Returns a file's day-by-day history for the last N days, one entry per day.
     *
     * @param Asset|int|string $file
     * @param int $days
     * @return array<int, array{date: string, count: int, userCount: int, crawlerCount: int}>
     */
    public function getDaily(Asset|int|string $file, int $days = 30): array
    {
        $identity = $this->resolveIdentity($file);

        if ($identity === null) {
            return [];
        }

        $today = DateTimeHelper::currentUTCDateTime();
        // Off a copy: `modify()` mutates in place, so modifying `$today` here
        // would make both bounds the start date and return a single day.
        $from = (clone $today)->modify('-' . (max(1, $days) - 1) . ' days');

        return $this->dailySeries(
            $identity['downloadKey'],
            $from->format('Y-m-d'),
            $today->format('Y-m-d'),
        );
    }

    /**
     * Resolves any supported file reference to a canonical tracking identity, or
     * `null` if it isn't trackable.
     *
     * @param Asset|int|string $file
     * @param bool $downloadFlag Whether the client flagged this as a forced download.
     * @return array{downloadKey: string, assetId: int|null, asset: Asset|null, sourceType: string, source: string, filename: string}|null
     */
    public function resolveIdentity(Asset|int|string $file, bool $downloadFlag = false): ?array
    {
        if ($file instanceof Asset) {
            return $this->_assetIdentity($file);
        }

        if (is_int($file) || ctype_digit((string)$file)) {
            $asset = Craft::$app->getAssets()->getAssetById((int)$file);

            return $asset ? $this->_assetIdentity($asset) : null;
        }

        $value = trim($file);

        if ($value === '') {
            return null;
        }

        // Excluded hosts are never tracked, even if they resolve to an asset.
        $host = strtolower((string)parse_url($value, PHP_URL_HOST));
        if ($host !== '' && in_array($host, array_map('strtolower', Plugin::getInstance()->getSettings()->excludedHosts), true)) {
            return null;
        }

        // Prefer unifying with a real asset so beacon hits and served hits share
        // one counter row.
        $asset = $this->_resolveAssetFromUrl($value);

        if ($asset !== null) {
            return $this->_assetIdentity($asset);
        }

        // A public beacon must not be able to mint counter rows for arbitrary,
        // never-pruned keys. Only track non-asset files when explicitly enabled.
        if (!Plugin::getInstance()->getSettings()->trackUnresolvedFiles) {
            return null;
        }

        if (!$this->_isTrackable($value, $downloadFlag)) {
            return null;
        }

        return $this->stringIdentity($value);
    }

    /**
     * Builds the identity array for a URL or path string, with none of the
     * gating `resolveIdentity()` applies.
     *
     * That gating exists to stop a public beacon minting counter rows for
     * arbitrary keys. A caller that has already established the file is real -
     * an import reading another plugin's history, say - has no untrusted input
     * to guard against, and needs the key regardless of how the site is
     * configured today. It goes through here so there is still exactly one
     * definition of what a `path:`/`url:` key looks like.
     *
     * @param string $value
     * @return array{downloadKey: string, assetId: int|null, asset: Asset|null, sourceType: string, source: string, filename: string}
     */
    public function stringIdentity(string $value): array
    {
        $parts = parse_url($value);
        $host = strtolower((string)($parts['host'] ?? ''));
        $path = (string)($parts['path'] ?? $value);
        $filename = basename(rawurldecode($path)) ?: $value;
        $type = ($host !== '') ? self::SOURCE_URL : self::SOURCE_PATH;

        // Key on host+path only, so query strings / cache-busters / fragments
        // don't fragment a single file's counter into many rows.
        $canonical = $host . $path;
        $source = ($host !== '')
            ? (($parts['scheme'] ?? 'https') . '://' . $host . $path)
            : $path;

        return [
            'downloadKey' => $type . ':' . sha1($canonical),
            'assetId' => null,
            'asset' => null,
            'sourceType' => $type,
            'source' => $source,
            'filename' => $filename,
        ];
    }

    /**
     * Returns the signed, counting download URL for an asset.
     *
     * From a control panel request this is built as a site URL rather than an
     * action URL: `UrlHelper::actionUrl()` prepends the CP trigger there, which
     * would hand back an `/admin/actions/...` link that's no use to the public.
     *
     * @param Asset $asset
     * @param array<string, mixed> $params Extra query params to append.
     * @return string
     */
    public function managedUrl(Asset $asset, array $params = []): string
    {
        // Note: the param is deliberately not named `token` - that's Craft's
        // reserved route-token param (generalConfig->tokenParam). On Craft 5.9+,
        // an unrecognised `?token=` makes Craft throw a 400 before this plugin's
        // controller ever runs, which would break every managed download link.
        $params['dlt'] = $this->signAsset((int)$asset->id);

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $trigger = Craft::$app->getConfig()->getGeneral()->actionTrigger;

            return UrlHelper::siteUrl($trigger . '/download-tracker/download', $params, null, $asset->siteId);
        }

        return UrlHelper::actionUrl('download-tracker/download', $params);
    }

    /**
     * Signs an asset ID into an opaque, tamper-proof token for a download URL.
     * The token carries an issue time so links can optionally be expired.
     *
     * @param int $assetId
     * @return string
     */
    public function signAsset(int $assetId): string
    {
        $payload = $assetId . '|' . DateTimeHelper::currentTimeStamp();

        return bin2hex(Craft::$app->getSecurity()->encryptByKey($payload));
    }

    /**
     * Recovers an asset ID from a signed token, or `null` if it's invalid or
     * (when a lifetime is configured) expired.
     *
     * @param string $token
     * @return int|null
     */
    public function unsignAsset(string $token): ?int
    {
        $token = trim($token);

        if ($token === '' || !ctype_xdigit($token)) {
            return null;
        }

        $ciphertext = @hex2bin($token);

        if ($ciphertext === false) {
            return null;
        }

        try {
            $value = Craft::$app->getSecurity()->decryptByKey($ciphertext);
        } catch (\Throwable) {
            return null;
        }

        // Payload is "assetId|issuedTimestamp".
        [$id, $issued] = array_pad(explode('|', $value, 2), 2, null);

        if (!ctype_digit((string)$id)) {
            return null;
        }

        $ttl = Plugin::getInstance()->getSettings()->signedUrlTtl;

        if ($ttl > 0) {
            if (!ctype_digit((string)$issued) || (DateTimeHelper::currentTimeStamp() - (int)$issued) > $ttl) {
                return null;
            }
        }

        return (int)$id;
    }

    /**
     * Runs a report/list query against the counters.
     *
     * @param array<string, mixed> $criteria Supported keys: search, sourceType,
     *   minCount, dateFrom, dateTo, orderBy, sort, limit, offset.
     * @return array<int, array<string, mixed>>
     */
    public function query(array $criteria = []): array
    {
        return $this->_baseQuery($criteria)->all();
    }

    /**
     * Returns the number of counter rows matching the given criteria (ignoring
     * limit/offset), for pagination.
     *
     * @param array<string, mixed> $criteria
     * @return int
     */
    public function queryTotal(array $criteria = []): int
    {
        $criteria['limit'] = null;
        $criteria['offset'] = null;

        return (int)$this->_baseQuery($criteria)->count();
    }

    /**
     * Returns the most-downloaded files.
     *
     * @param int $limit
     * @param array<string, mixed> $criteria
     * @return array<int, array<string, mixed>>
     */
    public function topDownloads(int $limit = 10, array $criteria = []): array
    {
        return $this->query(array_merge($criteria, [
            'orderBy' => 'count',
            'sort' => 'desc',
            'limit' => $limit,
        ]));
    }

    /**
     * Builds a CSV export of the given report criteria.
     *
     * @param array<string, mixed> $criteria
     * @return string
     */
    public function exportCsv(array $criteria = []): string
    {
        $criteria['limit'] = null;
        $criteria['offset'] = null;
        $rows = $this->query($criteria);

        $handle = fopen('php://temp', 'r+');
        // The two totals are appended rather than slotted in beside Downloads, so
        // every column anyone already parses by position stays where it was.
        fputcsv($handle, ['File', 'Downloads', 'Last downloaded', 'Type', 'Source', 'User downloads', 'Crawler downloads']);

        foreach ($rows as $row) {
            fputcsv($handle, [
                $this->_csvSafe($row['filename']),
                $row['count'],
                $row['lastDownloaded'],
                $row['sourceType'],
                $this->_csvSafe($row['source']),
                $row['userCount'],
                $row['crawlerCount'],
            ]);
        }

        rewind($handle);
        $csv = (string)stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Builds a CSV export of one file's day-by-day history.
     *
     * Every cell here is a server-generated date or an integer, so there's no
     * attacker-controlled text for `_csvSafe()` to neutralise - the file name is
     * deliberately kept out of the rows and put in the download's name instead.
     * Anything added later that carries user text must go through the guard.
     *
     * @param string $downloadKey
     * @param string $dateFrom A `Y-m-d` date.
     * @param string $dateTo A `Y-m-d` date.
     * @return string
     */
    public function exportDailyCsv(string $downloadKey, string $dateFrom, string $dateTo): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Date', 'Downloads', 'User downloads', 'Crawler downloads']);

        foreach ($this->dailySeries($downloadKey, $dateFrom, $dateTo) as $row) {
            fputcsv($handle, [
                $row['date'],
                $row['count'],
                $row['userCount'],
                $row['crawlerCount'],
            ]);
        }

        rewind($handle);
        $csv = (string)stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Deletes per-day rollup rows older than the retention window.
     *
     * @param int $retentionDays
     * @return int The number of rows deleted.
     */
    public function pruneDaily(int $retentionDays): int
    {
        if ($retentionDays <= 0) {
            return 0;
        }

        $cutoff = DateTimeHelper::currentUTCDateTime()
            ->modify("-$retentionDays days")
            ->format('Y-m-d');

        $db = Craft::$app->getDb();
        $table = DailyRecord::tableName();
        $total = 0;

        // Delete in batches so garbage collection never locks the whole table
        // (portable across MySQL/Postgres, which lack a DELETE … LIMIT in common).
        do {
            $ids = (new Query())
                ->select('id')
                ->from($table)
                ->where(['<', 'date', $cutoff])
                ->limit(1000)
                ->column();

            if ($ids) {
                $total += $db->createCommand()->delete($table, ['id' => $ids])->execute();
            }
        } while (count($ids) === 1000);

        return $total;
    }

    /**
     * An aggregate download report for a period, across every file: the total,
     * the most-downloaded files, and a daily total series. Built from the daily
     * rollup so it is period-scoped (unlike the all-time running counters).
     *
     * @return array{total: int, files: int, top: array<int, array{label: string, downloads: int}>, series: array<int, array{date: string, value: int}>}
     */
    public function reportForPeriod(string $from, string $to, int $limit = 10): array
    {
        $daily = DailyRecord::tableName();
        $counts = CountRecord::tableName();

        $inRange = static fn (Query $q): Query => $q
            ->from(['d' => $daily])
            ->andWhere(['>=', 'd.date', $from])
            ->andWhere(['<=', 'd.date', $to]);

        $total = (int) $inRange((new Query())->select(['t' => 'COALESCE(SUM([[d]].[[count]]), 0)']))->scalar();

        // Top files by downloads in the period, labelled from the counter row.
        $topRows = $inRange(
            (new Query())->select([
                'downloadKey' => 'd.downloadKey',
                'downloads' => 'SUM([[d]].[[count]])',
                'filename' => 'c.filename',
            ])
        )
            ->leftJoin(['c' => $counts], '[[c]].[[downloadKey]] = [[d]].[[downloadKey]]')
            ->groupBy(['d.downloadKey', 'c.filename'])
            ->orderBy(['downloads' => SORT_DESC])
            ->limit($limit)
            ->all();

        $top = array_map(static function (array $row): array {
            $label = (string) ($row['filename'] ?? '');

            return [
                'label' => $label !== '' ? $label : (string) $row['downloadKey'],
                'downloads' => (int) $row['downloads'],
            ];
        }, $topRows);

        // Daily totals across all files, filled to one point per day.
        $byDate = [];
        foreach (
            $inRange((new Query())->select(['date' => 'd.date', 'downloads' => 'SUM([[d]].[[count]])']))
                ->groupBy('d.date')
                ->all() as $row
        ) {
            $byDate[substr((string) $row['date'], 0, 10)] = (int) $row['downloads'];
        }

        $series = [];
        $period = new \DatePeriod(
            new \DateTimeImmutable($from),
            new \DateInterval('P1D'),
            (new \DateTimeImmutable($to))->modify('+1 day'),
        );
        foreach ($period as $day) {
            $date = $day->format('Y-m-d');
            $series[] = ['date' => $date, 'value' => $byDate[$date] ?? 0];
        }

        return ['total' => $total, 'files' => count($topRows), 'top' => $top, 'series' => $series];
    }

    // Private Methods
    // =========================================================================

    /**
     * Builds the identity array for an asset.
     *
     * @param Asset $asset
     * @return array{downloadKey: string, assetId: int|null, asset: Asset|null, sourceType: string, source: string, filename: string}
     */
    private function _assetIdentity(Asset $asset): array
    {
        try {
            $url = $asset->getUrl();
        } catch (\Throwable) {
            $url = null;
        }

        return [
            'downloadKey' => 'asset:' . $asset->id,
            'assetId' => (int)$asset->id,
            'asset' => $asset,
            'sourceType' => self::SOURCE_ASSET,
            'source' => $url ?: ('asset:' . $asset->id),
            'filename' => $asset->getFilename(),
        ];
    }

    /**
     * Neutralises spreadsheet formula injection by prefixing any cell value a
     * spreadsheet app would evaluate as a formula.
     *
     * @param mixed $value
     * @return string
     */
    private function _csvSafe(mixed $value): string
    {
        $value = (string)$value;

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Best-effort resolution of a local URL/path back to a Craft asset, so a
     * beacon hit and a served-download hit for the same file share one counter.
     *
     * @param string $urlOrPath
     * @return Asset|null
     */
    private function _resolveAssetFromUrl(string $urlOrPath): ?Asset
    {
        $path = (string)parse_url($urlOrPath, PHP_URL_PATH);

        if ($path === '') {
            return null;
        }

        $path = rawurldecode($path);
        $filename = basename($path);

        if ($filename === '') {
            return null;
        }

        foreach ($this->_volumeUrlPaths() as $volumeId => $volPath) {
            if (!str_starts_with($path, $volPath . '/')) {
                continue;
            }

            $subPath = ltrim(substr($path, strlen($volPath)), '/');
            $folderPath = trim(dirname($subPath), '.');
            $folderPath = $folderPath === '' ? '' : ($folderPath . '/');

            $query = Asset::find()
                ->volumeId($volumeId)
                ->filename($filename)
                ->limit(2);

            if ($folderPath !== '') {
                $query->folderPath($folderPath);
            }

            $assets = $query->all();

            if (count($assets) === 1) {
                return $assets[0];
            }

            // Ambiguous within the matched volume - fall back to a path/URL key.
            if (count($assets) > 1) {
                return null;
            }
        }

        return null;
    }

    /**
     * Returns a cached map of volume ID => public URL path, for resolving a
     * download URL back to a volume without re-reading the filesystems per hit.
     *
     * @return array<int, string>
     */
    private function _volumeUrlPaths(): array
    {
        if ($this->_volumeUrlPaths !== null) {
            return $this->_volumeUrlPaths;
        }

        $map = [];

        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            try {
                $rootUrl = $volume->getFs()->getRootUrl();
            } catch (\Throwable) {
                continue;
            }

            if (!$rootUrl) {
                continue;
            }

            $volPath = rtrim((string)parse_url($rootUrl, PHP_URL_PATH), '/');

            if ($volPath !== '') {
                $map[$volume->id] = $volPath;
            }
        }

        return $this->_volumeUrlPaths = $map;
    }

    /**
     * Returns whether a URL/path string is safe to track: same-site, and either
     * under a configured prefix, of a tracked extension, or a flagged download.
     *
     * @param string $value
     * @param bool $downloadFlag
     * @return bool
     */
    private function _isTrackable(string $value, bool $downloadFlag): bool
    {
        $settings = Plugin::getInstance()->getSettings();
        $host = strtolower((string)parse_url($value, PHP_URL_HOST));

        // Reject anything that isn't same-site (relative URLs have no host).
        if ($host !== '') {
            if (in_array($host, array_map('strtolower', $settings->excludedHosts), true)) {
                return false;
            }
            if (!in_array($host, $this->_siteHosts(), true)) {
                return false;
            }
        }

        $path = strtolower((string)(parse_url($value, PHP_URL_PATH) ?: $value));

        foreach ($settings->trackedPathPrefixes as $prefix) {
            $prefix = strtolower(trim((string)$prefix));
            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return true;
            }
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension !== '' && in_array($extension, $settings->normalizedExtensions(), true)) {
            return true;
        }

        return $downloadFlag && $settings->trackDownloadAttr;
    }

    /**
     * Returns the installation's site hostnames (lower-case), including the
     * current request host.
     *
     * @return string[]
     */
    private function _siteHosts(): array
    {
        if ($this->_siteHosts !== null) {
            return $this->_siteHosts;
        }

        $hosts = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $baseUrl = $site->getBaseUrl();
            if ($baseUrl) {
                $host = strtolower((string)parse_url($baseUrl, PHP_URL_HOST));
                if ($host !== '') {
                    $hosts[] = $host;
                }
            }
        }

        if (!Craft::$app->getRequest()->getIsConsoleRequest()) {
            $hosts[] = strtolower(Craft::$app->getRequest()->getHostName() ?? '');
        }

        return $this->_siteHosts = array_values(array_unique(array_filter($hosts)));
    }

    /**
     * Builds the counter query for the given report/list criteria.
     *
     * @param array<string, mixed> $criteria
     * @return Query
     */
    private function _baseQuery(array $criteria): Query
    {
        $counts = CountRecord::tableName();
        $query = (new Query())->from(['c' => $counts]);

        $dateFrom = $criteria['dateFrom'] ?? null;
        $dateTo = $criteria['dateTo'] ?? null;

        $select = [
            'id' => 'c.id',
            'downloadKey' => 'c.downloadKey',
            'assetId' => 'c.assetId',
            'sourceType' => 'c.sourceType',
            'source' => 'c.source',
            'filename' => 'c.filename',
            'lastDownloaded' => 'c.lastDownloaded',
        ];

        if ($dateFrom || $dateTo) {
            $sub = (new Query())
                ->select([
                    'downloadKey',
                    'rangeCount' => new Expression('SUM([[count]])'),
                    'rangeCrawlerCount' => new Expression('SUM([[crawlerCount]])'),
                ])
                ->from(DailyRecord::tableName());

            if ($dateFrom) {
                $sub->andWhere(['>=', 'date', $dateFrom]);
            }
            if ($dateTo) {
                $sub->andWhere(['<=', 'date', $dateTo]);
            }

            $sub->groupBy('downloadKey');

            $query->innerJoin(['d' => $sub], '[[d.downloadKey]] = [[c.downloadKey]]');
            $select['count'] = 'd.rangeCount';
            $select['crawlerCount'] = 'd.rangeCrawlerCount';
            // Derived from the subquery's own output columns rather than the
            // aliases beside it, which MySQL wouldn't allow.
            $select['userCount'] = new Expression('[[d]].[[rangeCount]] - [[d]].[[rangeCrawlerCount]]');
            $countColumn = 'd.rangeCount';
        } else {
            $select['count'] = 'c.count';
            $select['crawlerCount'] = 'c.crawlerCount';
            $select['userCount'] = new Expression('[[c]].[[count]] - [[c]].[[crawlerCount]]');
            $countColumn = 'c.count';
        }

        $query->select($select);

        if (!empty($criteria['search'])) {
            $query->andWhere(['like', 'c.filename', $criteria['search']]);
        }
        if (!empty($criteria['sourceType'])) {
            $query->andWhere(['c.sourceType' => $criteria['sourceType']]);
        }
        if (isset($criteria['minCount']) && $criteria['minCount'] !== '' && $criteria['minCount'] !== null) {
            $query->andWhere(['>=', $countColumn, (int)$criteria['minCount']]);
        }

        // Order by the SELECT aliases (count / filename / lastDownloaded / …).
        $orderColumn = match ($criteria['orderBy'] ?? 'count') {
            'filename' => 'filename',
            'lastDownloaded' => 'lastDownloaded',
            'crawlerCount' => 'crawlerCount',
            'userCount' => 'userCount',
            default => 'count',
        };
        $sort = strtolower((string)($criteria['sort'] ?? 'desc')) === 'asc' ? SORT_ASC : SORT_DESC;
        $query->orderBy([$orderColumn => $sort]);

        if (array_key_exists('limit', $criteria)) {
            if ($criteria['limit'] !== null) {
                $query->limit((int)$criteria['limit']);
            }
        } else {
            $query->limit(100);
        }
        if (!empty($criteria['offset'])) {
            $query->offset((int)$criteria['offset']);
        }

        return $query;
    }
}
