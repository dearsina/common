<?php

namespace App\Common\SQL\mySQL;

use App\Common\Exception\MySqlException;
use App\Common\str;

use mysqli_sql_exception;
use Ramsey\Uuid\Codec\TimestampFirstCombCodec;
use Ramsey\Uuid\Generator\CombGenerator;
use Ramsey\Uuid\UuidFactory;
use Swoole\IDEHelper\Exception;
use Swoole\IDEHelper\StubGenerators\Swoole;

/**
 * Reset global vars related to SQL calls.
 * Mostly used for bug tracking.
 */
$_SESSION['database_calls'] = 0;
$_SESSION['queries'] = [];

/**
 * Class mySQL
 * An update to the sql() class.
 *
 * @package App\Common
 * @version 3
 */
class mySQL extends Common {
	/**
	 * @var \mysqli
	 */
	protected \mysqli $mysqli;

	/**
	 * @var mySQL
	 */
	private static $instance;

	/**
	 * Connects to the SQL server, runs settings queries
	 * The constructor is private so that the class can be run in static mode
	 *
	 */
	public function __construct()
	{
		$driver = new \mysqli_driver();
		$driver->report_mode = MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR;
		$this->mysqli = self::getNewConnection();
	}

	public static function getNewConnection(?int $retry = 0): \mysqli
	{
		try {
			# Connect to the mySQL server
			if(!$mysqli = @new \mysqli($_ENV['db_servername'], $_ENV['db_username'], $_ENV['db_password'], $_ENV['db_database'])){
				// An attempt to suppress the "Warning:  mysqli::__construct(): Error while reading greeting packet" error
				// Keep this as a native exception so it enters the bounded retry path below.
				throw new mysqli_sql_exception("New SQL connection error: " . mysqli_connect_error(), mysqli_connect_errno());
			}

			# Ensure everything is UTF8mb4
			$mysqli->set_charset('utf8mb4');

			/**
			 * Ensure PHP and mySQL time zones are in sync.
			 *
			 * This DateTime call looks harmless, but it can throw \DateError if PHP
			 * temporarily cannot read its timezone database. That normally points to
			 * a host/container issue such as missing/corrupt tzdata, an FPM chroot
			 * without /usr/share/zoneinfo, or a transient filesystem/access problem.
			 *
			 * The error is intermittent in production, so the catch block below treats
			 * this specific failure the same way as a transient connection failure:
			 * close anything opened so far, wait briefly, and retry the whole connection
			 * setup instead of killing the request/script immediately.
			 */
			$offset = (new \DateTime())->format("P");
			$mysqli->query("SET time_zone='$offset';");
		}

		catch(\Throwable $e) {
			/**
			 * This deliberately catches \Throwable instead of only \mysqli_sql_exception.
			 *
			 * Why:
			 * - mysqli_sql_exception covers normal MySQL connection/query setup failures.
			 * - DateError extends Error, not Exception, so it would bypass a normal
			 *   catch(\Exception) or catch(\mysqli_sql_exception) block and crash PHP.
			 *
			 * Guardrail:
			 * Do not retry every Throwable. Most other Throwables are programming errors
			 * or hard configuration problems that should fail loudly. Only the known
			 * transient startup failures are allowed through the retry path below.
			 */
			$retryable = $e instanceof \mysqli_sql_exception || (class_exists(\DateError::class, false) && $e instanceof \DateError);

			if(!$retryable){
				throw $e;
			}

			/**
			 * The failure can happen after mysqli has already connected but before this
			 * method returns the connection to callers. For example, DateTime can fail
			 * while calculating the timezone offset after the connection and charset are
			 * already established.
			 *
			 * Close that half-initialised connection before retrying so intermittent
			 * DateError failures do not leak MySQL connections.
			 */
			if(isset($mysqli) && $mysqli instanceof \mysqli){
				$mysqli->close();
			}

			if($retry < 3){
				$retry++;
				/**
				 * Retry only a few times. If tzdata/MySQL is genuinely broken, continuing
				 * forever would tie up workers and make the outage worse.
				 *
				 * Backoff schedule:
				 * - retry 1 waits about 3 seconds
				 * - retry 2 waits about 6 seconds
				 * - retry 3 waits about 9 seconds
				 *
				 * The small random jitter prevents multiple workers from all reconnecting
				 * at exactly the same moment after a shared transient failure.
				 */
				usleep(($retry * 3000000) + random_int(0, 500000));
				return self::getNewConnection($retry);
			}

			/**
			 * If there is an error connecting,
			 * put together a custom response,
			 * and stop everything, because
			 * without a database connection,
			 * nothing can be done.
			 */
			$message = "New SQL connection error [{$e->getCode()}]: {$e->getMessage()}. Retried {$retry} times."
				. " Connection context: " . self::getConnectionFailureContext();

			# There is no point in continuing
			if(str::runFromCLI()){
				# Will somehow throw an error saying "MySQL server has gone away"
				throw new \Swoole\ExitException($message);
			}
			else {
				/**
				 * A connection failure cannot be written to the database without starting
				 * another connection attempt and resetting the retry counter. Log it to
				 * PHP-FPM's error log instead so this request can terminate normally.
				 */
				throw MySqlException::fromConnectionFailure($message, $e->getCode(), $e);
			}
		}

		return $mysqli;
	}

	/**
	 * Add enough non-secret context to diagnose connection configuration and routing failures.
	 *
	 * REMOTE_ADDR is the web server's view of the requester. When a trusted reverse proxy is
	 * configured correctly it may already contain the original client address; otherwise it is
	 * the proxy address. Forwarded headers are deliberately excluded because they are spoofable
	 * unless the application's trusted-proxy boundary is known here.
	 *
	 * Never include the database password itself in an exception or log. Besides exposing the
	 * credential to log readers, exception text is commonly copied into alerts and tickets.
	 */
	private static function getConnectionFailureContext(): string
	{
		$context = [
			"sapi" => PHP_SAPI,
			"request_remote_addr" => $_SERVER['REMOTE_ADDR'] ?? NULL,
			"application_server_addr" => $_SERVER['SERVER_ADDR'] ?? NULL,
			"database_host" => self::getDiagnosticEnvironmentValue('db_servername'),
			"database_username" => self::getDiagnosticEnvironmentValue('db_username'),
			"database_name" => self::getDiagnosticEnvironmentValue('db_database'),
			"database_password" => self::getDiagnosticEnvironmentValue('db_password', true),
			"database_password_fingerprint" => self::getDiagnosticSecretFingerprint('db_password'),
			"database_password_version" => self::getDiagnosticEnvironmentValue('db_password_version'),
		];

		return json_encode($context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
			?: '{"diagnostic_encoding":"failed"}';
	}

	/**
	 * Report whether configuration exists while ensuring secret values never reach the log.
	 */
	private static function getDiagnosticEnvironmentValue(string $key, bool $secret = false): string
	{
		if(!array_key_exists($key, $_ENV) || $_ENV[$key] === NULL){
			return '<missing>';
		}

		$value = (string)$_ENV[$key];
		if($value === ''){
			return '<empty>';
		}

		return $secret ? '<configured; redacted>' : $value;
	}

	/**
	 * Return a short, stable fingerprint so operators can compare deployed secret versions
	 * without copying any literal password characters into logs, alerts, or tickets.
	 *
	 * This remains password-derived data and must only be written to restricted internal logs.
	 */
	private static function getDiagnosticSecretFingerprint(string $key): string
	{
		if(!array_key_exists($key, $_ENV) || $_ENV[$key] === NULL){
			return '<missing>';
		}

		$value = (string)$_ENV[$key];
		if($value === ''){
			return '<empty>';
		}

		return 'sha256:' . substr(hash('sha256', $value), 0, 16);
	}

	/**
	 * Keep the shared request-scoped SQL instance aligned with a reconnected mysqli handle.
	 */
	public static function replaceSharedConnection(\mysqli $mysqli): void
	{
		if(self::$instance instanceof self){
			self::$instance->mysqli = $mysqli;
		}
	}

	private function __clone()
	{
		// Prevent the cloning of the object
	}

	public function __wakeup()
	{
		// Stopping unserializing of object
	}

	/**
	 * @return mySQL
	 */
	public static function getInstance()
	{
		// Check if instance is already exists
		if(self::$instance == NULL){
			self::$instance = new mySQL();
		}

		return self::$instance;
	}

	/**
	 * Run a SQL SELECT statement.
	 * Expects either a query array or string.
	 *
	 * <code>
	 * $this->sql->select([
	 *    "db" => "",
	 *    "table" => "",
	 *    "export" => [
	 *        "format" => $vars['format'],
	 *        "header" => $dashboard_tile['form_field_ids'],
	 *    ],
	 *    "include_removed" => true,
	 * ]);
	 * </code>
	 *
	 * @param array|string $a
	 * @param bool|null    $return_query
	 *
	 * @return array|bool|string
	 */
	public function select($a, ?bool $return_query = NULL)
	{
		if(is_string($a)){
			//If the select method variable is just a SQL string
			$sql = new Run($this->mysqli);
			$results = $sql->run($a);
			return $results['rows'];
		}

		if(!is_array($a)){
			//If it's not an array
			throw new mysqli_sql_exception("SQL select calls must be either in array or string format.");
		}

		# Reconnect (for long-running scripts)
		if($a['reconnect']){
			$this->reconnect();
		}

		# Generate SQL, run query, return results
		return $this->runWithSchemaCacheRefreshRetry(function() use ($a, $return_query){
			$sql = new Select($this->mysqli);
			return $sql->select($a, $return_query);
		});
	}

	/**
	 * <code>
	 * $rel_id = $this->sql->insert([
	 *    "table" => "",
	 *    "db" => "",
	 *    "set" => $set,
	 *    "user_id" => false,
	 *    "ignore_empty" => true
	 * ]);
	 * </code>
	 *
	 * @param array     $a
	 * @param bool|null $return_query
	 *
	 * @return mixed
	 */
	public function insert(array $a, ?bool $return_query = NULL)
	{
		return $this->call($a, $return_query, __FUNCTION__);
	}

	public function update(array $a, ?bool $return_query = NULL)
	{
		return $this->runWithSchemaCacheRefreshRetry(function() use ($a, $return_query){
			# Reconnect (for long running scripts)
			if($a['reconnect']){
				$this->reconnect();
			}
			$sql = new Update($this->mysqli);
			return $sql->update($a, $return_query);
		});
	}

	public function remove(array $a, ?bool $return_query = NULL)
	{
		return $this->call($a, $return_query, __FUNCTION__);
	}

	public function restore(array $a, ?bool $return_query = NULL)
	{
		return $this->call($a, $return_query, __FUNCTION__);
	}

	public function delete(array $a, ?bool $return_query = NULL)
	{
		return $this->call($a, $return_query, __FUNCTION__);
	}

	private function call(array $a, ?bool $return_query, $call)
	{
		if(!is_array($a)){
			throw new mysqli_sql_exception("SQL {$call} calls must be in an array format.");
		}

		return $this->runWithSchemaCacheRefreshRetry(function() use ($a, $return_query, $call){
			# Reconnect (for long running scripts)
			if($a['reconnect']){
				$this->reconnect();
			}

			$class = __NAMESPACE__ . '\\' . ucfirst($call);

			# Generate SQL, run query, return results
			$sql = new $class($this->mysqli);
			return $sql->{$call}($a, $return_query);
		});
	}

	/**
	 * Run an array-built SQL operation, clearing schema metadata and rebuilding once if MySQL
	 * reports an unknown column.
	 *
	 * Raw SQL strings are intentionally not handled here because they cannot be rebuilt from
	 * refreshed metadata; the useful recovery path is for query arrays that pass through the
	 * metadata-aware builders.
	 *
	 * @param callable $callback
	 *
	 * @return mixed
	 * @throws \Throwable
	 */
	private function runWithSchemaCacheRefreshRetry(callable $callback)
	{
		try {
			return $callback();
		}
		catch(\Throwable $e) {
			if(!$this->isMissingColumnSchemaError($e)){
				throw $e;
			}

			$this->invalidateAllSchemaCaches();

			return $callback();
		}
	}

	/**
	 * Given a fully formatted SQL query, runs it and returns an array
	 * with the following keys:
	 *  - `query` The SQL query just run
	 *  - `rows` (SELECT only), the rows matching the query
	 *  - `num_rows` (SELECT only) The number of rows found by the query
	 *  - `affected_rows` The number of rows affected by the query
	 *
	 * @param $query
	 *
	 * @return array
	 */
	public function run($query): array
	{
		$sql = new Run($this->mysqli);
		return $sql->run($query);
	}

	/**
	 * Reconnects to a mySQL server.
	 * Can be run even if the connection is still active.
	 *
	 * This is only really useful for when long-running
	 * scripts that can stay dormant for extended periods
	 * of time want to reconnect to the mySQL server.
	 *
	 * @param int|null $tries Used to keep track of re-tries.
	 *
	 * @return bool
	 */
	protected function reconnect(?int $tries = 0): bool
	{
		try {
			if($this->connectionHandleIsClosed() || !@$this->mysqli->ping()){
				throw new mysqli_sql_exception("SQL ping error: " . mysqli_connect_error(), mysqli_connect_errno());
			}
			return true;
		}
		catch(mysqli_sql_exception $e) {
			if($tries < 4){
				# Close the connection
				$this->closeConnectionSilently();
				# Sleep
				sleep($tries);
				try {
					# Create a new connection
					$this->replaceConnection(self::getNewConnection());
					return true;
				}
				catch(\Throwable $reconnect_error) {
					# Count the try
					$tries++;
					# Rerun the reconnection
					return $this->reconnect($tries);
				}
			}
		}
		return false;
	}

	/**
	 * Frees up memory as the "queries" session variable is cleared.
	 * The "queries" session variable stores every single query run.
	 *
	 * @return void
	 */
	public function freeUpMemory(): void
	{
		unset($_SESSION['query']);
		unset($_SESSION['database_calls']);
		unset($_SESSION['query_timer']);

		$_SESSION['queries'] = [];
		\App\Common\SQL\Info\Info::flushCache(); // Cached Info() results
	}

	/**
	 * Disconnects from the mySQL server.
	 * @return bool
	 */
	public function disconnect()
	{
		if(@$this->mysqli->thread_id){
			//if a connection has been opened
			$this->mysqli->close();
		}
		return true;
	}
}
