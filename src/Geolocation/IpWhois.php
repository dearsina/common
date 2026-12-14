<?php

namespace App\Common\Geolocation;

use App\Common\CronJob\RunOutput;
use App\Common\SQL\Factory;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/** Keyless, quota-controlled location enrichment shared by requests and cron. */
final class IpWhois {
	/** Maximum requests in any rolling 24-hour period, across all workers. */
	public const DAILY_LIMIT = 1000;
	/** Leave some of the free allowance available for interactive fallbacks. */
	public const BACKFILL_LIMIT = 900;
	/** Shared SQL connection, also used for the short quota reservation lock. */
	private object $sql;
	/** HTTP transport; injectable for deterministic provider failure tests. */
	private ClientInterface $client;
	/** Whether this run should stop because the quota or provider is unavailable. */
	private bool $halted = false;

	/** Create an enrichment service without opening a second database connection. */
	public function __construct(?object $sql = NULL, ?ClientInterface $client = NULL)
	{
		$this->sql = $sql ?? Factory::getInstance();
		$this->client = $client ?? new Client([
			'base_uri' => 'https://ipwho.is',
			'connect_timeout' => 2,
			'timeout' => 4,
			'http_errors' => false,
			'allow_redirects' => false,
			'idn_conversion' => false,
		]);
	}

	/** Missing postal codes alone are common and do not justify another lookup. */
	public static function needsEnrichment(array $row): bool
	{
		return empty($row['country_code']) || empty($row['city'])
			|| (empty($row['region_name']) && empty($row['region']));
	}

	/** Merge location fields only, retaining the primary provider's security data. */
	public static function merge(array $row, array $fallback): array
	{
		if(!empty($row['country_code']) && strcasecmp($row['country_code'], $fallback['country_code'] ?? '') !== 0){
			return $row;
		}
		$region = ($row['region_name'] ?? NULL) ?: ($row['region'] ?? NULL);
		if($region && !empty($fallback['region']) && strcasecmp($region, $fallback['region']) !== 0){
			// Do not create a city/province combination contradicted by a provider.
			return $row;
		}
		$improves_city = empty($row['city']) && !empty($fallback['city']);
		foreach(['country_code', 'country_name', 'continent_code', 'continent_name', 'city', 'region_code', 'calling_code', 'asn'] as $field){
			if(empty($row[$field]) && isset($fallback[$field]) && $fallback[$field] !== ''){
				$row[$field] = $fallback[$field];
			}
		}
		foreach([
			'region' => 'region_name',
			'postal' => 'zip',
		] as $field => $legacy){
			if(empty($row[$field]) && empty($row[$legacy]) && !empty($fallback[$field])){
				$row[$field] = $fallback[$field];
			}
		}
		// Replace a country centroid when the fallback adds a city. Coordinates
		// always travel as a pair from one provider.
		if(isset($fallback['latitude'], $fallback['longitude'])
			&& ($improves_city || !isset($row['latitude'], $row['longitude']) || $row['latitude'] === '' || $row['longitude'] === '')){
			$row['latitude'] = $fallback['latitude'];
			$row['longitude'] = $fallback['longitude'];
		}
		return $row;
	}

	/** Convert a successful IPWhois response to our existing geolocation schema. */
	public static function normalise(array $payload, string $ip): ?array
	{
		if(($payload['success'] ?? false) !== true || ($payload['ip'] ?? NULL) !== $ip
			|| !preg_match('/^[A-Z]{2}$/', $payload['country_code'] ?? '')){
			return NULL;
		}
		$row = array_intersect_key($payload, array_flip([
			'country_code', 'continent_code', 'city', 'region', 'region_code', 'postal', 'calling_code',
		]));
		$row['country_name'] = $payload['country'] ?? NULL;
		$row['continent_name'] = $payload['continent'] ?? NULL;
		if(is_numeric($payload['latitude'] ?? NULL) && is_numeric($payload['longitude'] ?? NULL)
			&& abs((float)$payload['latitude']) <= 90 && abs((float)$payload['longitude']) <= 180){
			$row['latitude'] = $payload['latitude'];
			$row['longitude'] = $payload['longitude'];
		}
		if(!empty($payload['connection']['asn'])){
			$row['asn'] = [
				'asn' => 'AS' . preg_replace('/^AS/i', '', (string)$payload['connection']['asn']),
				'name' => $payload['connection']['org'] ?? $payload['connection']['isp'] ?? NULL,
				'domain' => $payload['connection']['domain'] ?? NULL,
			];
		}
		return array_filter($row, static fn($value) => $value !== NULL && $value !== '');
	}

	/** Fill an incomplete result, persisting only changed fields on existing rows. */
	public function enrich(array $row): array
	{
		global $user_id;
		if($this->halted){
			return $row;
		}
		$ip = $row['ip'] ?? '';
		if(!self::needsEnrichment($row) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)){
			return $row;
		}
		try {
			$id = $this->reserve($ip);
			if(!$id){
				return $row;
			}
			$response = $this->client->request('GET', '/' . $ip, [
				'headers' => [
					'Accept' => 'application/json',
				],
			]);
			$status = $response->getStatusCode();
			if($status === 429){
				$retry = $response->getHeaderLine('Retry-After');
				$seconds = ctype_digit($retry) ? (int)$retry : (strtotime($retry) ?: time() + 86400) - time();
				$this->record($id, [
					'blocked_until' => gmdate('Y-m-d H:i:s', time() + max(60, $seconds)),
				]);
				$this->halted = true;
				return $row;
			}
			if($status !== 200){
				$this->halted = true;
				return $row;
			}
			$payload = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
			$fallback = is_array($payload) ? self::normalise($payload, $ip) : NULL;
			$this->record($id, [
				'payload' => $fallback,
			]);
			if(!$fallback){
				// Invalid/failed payloads retain the shorter one-day retry delay.
				return $row;
			}
			$merged = self::merge($row, $fallback);
			$changes = array_filter($merged, static fn($value, $key) => !array_key_exists($key, $row) || $value !== $row[$key], ARRAY_FILTER_USE_BOTH);
			if($changes && !empty($row['geolocation_id'])){
				$this->sql->update([
					'db' => 'app',
					'table' => 'geolocation',
					'id' => $row['geolocation_id'],
					'set' => $changes,
					'user_id' => $user_id ?: false,
					'grow' => true,
				]);
			}
			$this->record($id, [
				'retry_after' => gmdate('Y-m-d H:i:s', time() + 90 * 86400),
			]);
			return $merged;
		}
		catch(\Throwable $e) {
			// Provider/schema failures must never prevent a connection or signing.
			$this->halted = true;
			error_log('IPWhois enrichment unavailable: ' . get_class($e) . ': ' . substr(str_replace(["\r", "\n"], ' ', $e->getMessage()), 0, 300));
			return $row;
		}
	}

	/** Reserve a request atomically, enforcing both rolling quota and IP cooldown. */
	private function reserve(string $ip): ?string
	{
		$lock = $this->sql->select("SELECT GET_LOCK('ipwhois_quota', 0) AS acquired");
		if((int)($lock[0]['acquired'] ?? 0) !== 1){
			$this->halted = true;
			return NULL;
		}
		try {
			$usage = $this->sql->select("SELECT COUNT(*) AS requests FROM app.ipwhois_lookup WHERE requested_at > UTC_TIMESTAMP() - INTERVAL 1 DAY");
			$blocked = $this->sql->select("SELECT 1 FROM app.ipwhois_lookup WHERE blocked_until > UTC_TIMESTAMP() LIMIT 1");
			if((int)$usage[0]['requests'] >= self::DAILY_LIMIT || $blocked){
				$this->halted = true;
				return NULL;
			}
			// $ip has already passed FILTER_VALIDATE_IP; hex avoids SQL quoting.
			$hex = bin2hex($ip);
			$recent = $this->sql->select("SELECT 1 FROM app.ipwhois_lookup WHERE ip = CONVERT(0x{$hex} USING utf8mb4) AND retry_after > UTC_TIMESTAMP() LIMIT 1");
			if($recent){
				return NULL;
			}
			return $this->createAttempt($ip);
		}
		finally {
			$this->sql->select("SELECT RELEASE_LOCK('ipwhois_quota')");
		}
	}

	/** Record requests before sending; skipped private IPs do not consume quota. */
	private function createAttempt(string $ip, bool $request = true): string
	{
		global $user_id;
		$id = bin2hex(random_bytes(16));
		$this->sql->insert([
			'db' => 'app',
			'table' => 'ipwhois_lookup',
			'set' => [
				'ipwhois_lookup_id' => $id,
				'ip' => $ip,
				'requested_at' => $request ? gmdate('Y-m-d H:i:s') : NULL,
				'retry_after' => gmdate('Y-m-d H:i:s', time() + ($request ? 1 : 90) * 86400),
				'created' => gmdate('Y-m-d H:i:s'),
				'created_by' => $user_id ?: NULL,
			],
			'user_id' => $user_id ?: false,
			// Preserve the explicitly assigned 32-character ID and supply creation metadata above.
			'include_meta' => false,
		]);
		return $id;
	}

	/** Persist lookup provenance with update metadata, retaining the original request timestamp. */
	private function record(string $id, array $set): void
	{
		global $user_id;
		$this->sql->update([
			'db' => 'app',
			'table' => 'ipwhois_lookup',
			'id' => $id,
			'set' => $set,
			'user_id' => $user_id ?: false,
		]);
	}

	/** Backfill signature IPs first, using descending geolocation IDs within each group. */
	public function cron(): bool
	{
		if(PHP_SAPI !== 'cli'){
			throw new \RuntimeException('IPWhois backfills can only run from the command line.');
		}
		$eligible = "SELECT g.* FROM app.geolocation g
			WHERE g.removed IS NULL AND g.ip IS NOT NULL
			AND (COALESCE(g.country_code, '') = '' OR COALESCE(g.city, '') = ''
				OR (COALESCE(g.region, '') = '' AND COALESCE(g.region_name, '') = ''))
			AND NOT EXISTS (SELECT 1 FROM app.ipwhois_lookup l WHERE l.ip = g.ip AND l.retry_after > UTC_TIMESTAMP())";
		$signature = "EXISTS (SELECT 1 FROM user_data.client_signature cs WHERE cs.ip = g.ip)";
		// Two limited index scans avoid sorting every incomplete geolocation by
		// a computed priority. EXISTS also avoids duplicate IPs for repeat signers.
		$rows = $this->sql->select($eligible . " AND {$signature}
			ORDER BY g.geolocation_id DESC LIMIT " . self::BACKFILL_LIMIT) ?: [];
		$remaining = self::BACKFILL_LIMIT - count($rows);
		if($remaining > 0){
			$others = $this->sql->select($eligible . " AND NOT {$signature}
				ORDER BY g.geolocation_id DESC LIMIT {$remaining}") ?: [];
			$rows = array_merge($rows, $others);
		}
		$processed = 0;
		$improved = 0;
		foreach($rows ?: [] as $row){
			if(!filter_var($row['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)){
				// Defer these rows too, so they cannot repeatedly occupy the batch.
				$this->createAttempt($row['ip'], false);
				++$processed;
				continue;
			}
			$result = $this->enrich($row);
			++$processed;
			$improved += (int)($result !== $row);
			if($this->halted){
				break;
			}
			usleep(100000);
		}
		if(RunOutput::isActive()){
			RunOutput::metric('ipwhois_processed', $processed, 'IPs');
			RunOutput::metric('ipwhois_improved', $improved, 'IPs');
			$message = "IPWhois backfill processed {$processed} records and enriched {$improved}.";
			if($this->halted){
				RunOutput::warning($message . ' Stopped at quota, provider or database limit.');
			}
			else {
				RunOutput::success($message);
			}
		}
		return true;
	}
}
