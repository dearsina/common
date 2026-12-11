<?php


namespace App\Common\SQL\mySQL;

use App\Common\Exception\BadRequest;
use App\Common\Exception\MySqlException;
use App\Common\Log;
use App\Common\OAuth2\OAuthTokenCipher;
use App\Common\str;
use mysqli_sql_exception;
use Exception;

/**
 * Class Common
 * Common is an abstract base class for all the different SQL query types.
 * Any method that is shared between more than 1 query type is found here.
 * @package App\Common\SQL\mySQL
 */
abstract class Common {
	/**
	 * The character(s) that separate the database name from the table name in an alias.
	 */
	const DB_TABLE_SEPARATOR = "::";

	/**
	 * The character(s) that separate the table name from the column name in an alias
	 */
	const TABLE_COL_SEPARATOR = ".";

	/**
	 * The on-disk schema cache format version.
	 */
	private const SCHEMA_CACHE_FILE_VERSION = 1;

	/**
	 * How long the shared schema metadata file can be used before it is considered stale.
	 *
	 * App-driven schema changes call this class with `$refresh = true`, so they invalidate the
	 * cache immediately. The TTL protects against manual DDL or deploy-time schema changes that
	 * happen outside this SQL helper.
	 */
	private const SCHEMA_CACHE_FILE_TTL_SECONDS = 300;

	/**
	 * The database object given by the root class.
	 * @var \mysqli
	 */
	protected \mysqli $mysqli;

	/**
	 * Is SELECT query to be distinct?
	 * @var bool
	 */
	protected bool $distinct = false;

	/**
	 * Is this a STRAIGHT_JOIN query?
	 * Only applies to SELECT queries, and forces the order of the joins to be the same as the order of the tables.
	 * This is useful when you know the order of the joins will be more efficient, and want to override the mySQL optimiser's decision.
	 * @var bool
	 */
	protected bool $straight_join = false;

	/**
	 * An array of meta-columns that exist
	 * in (almost) every table on the database.
	 *
	 * They contain information about who and when
	 * a record was created, updated or removed.
	 *
	 * @var array
	 */
	protected array $meta_columns = [
		"created",
		"created_by",
		"updated",
		"updated_by",
		"removed",
		"removed_by",
	];

	/**
	 * A single array of database, table, column name definitions,
	 * so that multiple calls to the same table definition doesn't result
	 * in multiple database calls. Is structured like so:
	 *
	 * `database` -> `table` -> `column` -> `Column metadata`
	 *
	 * @var array
	 */
	protected array $meta = [];

	/**
	 * Used exclusively by GROUP_CONCAT().
	 * @var string|null
	 */
	protected ?string $separator;

	/**
	 * An array where the keys are table aliases (prefixed with database if not
	 * the same database as the main table) and values are the number of times
	 * that combo is being used by this query.
	 *
	 * @var array
	 */
	protected array $table_aliases_in_use = [];

	/**
	 * The main table.
	 * An array containing the following child keys:
	 *  - name, the name of the table
	 *  - alias, the table alias
	 *  - db, the database of the table
	 *  - id, the table ID column name
	 * @var array
	 */
	protected array $table = [];

	/**
	 * An array of CTEs, where the key
	 * is the CTE alias and the value is the CTE query.
	 *
	 * @var array
	 */
	protected array $ctes = [];

	/**
	 * Columns belonging to the main table.
	 * @var array|null
	 */
	protected ?array $columns = [];

	/**
	 * Contains the names of the columns where HTML content is accepted.
	 * @var array|null
	 */
	protected ?array $html = [];

	/**
	 * Array of columns that will be populated,
	 * either by INSERT or UPDATE queries.
	 * @var array|null
	 */
	protected ?array $set = [];

	/**
	 * The potential joins. The first key will be the type of join, either INNER or LEFT/RIGHT
	 * @var array|null
	 */
	protected ?array $join = [];

	/**
	 * Contains any custom group bys in the query.
	 * @var array|null
	 */
	protected ?array $group_by = [];

	/**
	 * Contains the order bys of the main table.
	 * @var array|null
	 */
	protected ?array $order_by = [];

	/**
	 * The LIMIT string.
	 * @var string|null
	 */
	protected ?string $limit = NULL;

	/**
	 * An array containing table, db, etc, with keys as names,
	 * and whether they exist or not as boolean values.
	 * @var array
	 */
	protected array $exists = [];

	/**
	 * An array containing the main table where conditions.
	 * @var array|null
	 */
	protected ?array $where = [];
	protected ?array $tableAliasWithWhere = [];

	/**
	 * All the table aliases with an order by
	 * @var array|null
	 */
	protected ?array $tableAliasWithOrder = [];

	/**
	 * Indicates whether the persistent schema cache has been hydrated during the current request.
	 *
	 * This flag is retained for backwards-compatible object state, but the real request-level
	 * hydration guard is static so short-lived query helpers share one metadata cache.
	 *
	 * @var bool 
	 */
	private bool $isHydrated = false;

	/**
	 * Request-scoped cache of real database metadata.
	 *
	 * Query helpers are short-lived and repeatedly instantiated during one request, so this static
	 * cache prevents each helper from copying/parsing the same session or file payload.
	 *
	 * @var array
	 */
	private static array $persistentSchemaCache = [];

	/**
	 * Whether the request-scoped persistent schema cache has been hydrated.
	 *
	 * @var bool
	 */
	private static bool $persistentSchemaCacheHydrated = false;

	/**
	 * Request-scoped record of missing real-table columns that have already forced one refresh.
	 *
	 * @var array
	 */
	private static array $missingColumnRefreshAttempts = [];

	/**
	 * Seed the query helper with the shared mysqli connection owned by the root SQL class.
	 *
	 * Child query builders are short-lived and are created repeatedly during a request, so
	 * they receive the already-open connection instead of opening their own.
	 *
	 * @param \mysqli|null $mysqli The active request-scoped MySQL connection.
	 */
	public function __construct(?\mysqli $mysqli = NULL)
	{
		$this->mysqli = $mysqli;
	}

	/**
	 * Replace the current mysqli handle and update the shared root SQL instance as well.
	 *
	 * Query helpers are short-lived, but the root mySQL singleton is reused across a request.
	 * When a helper has to reconnect, the singleton must be kept in sync or later helpers will
	 * be seeded with a stale closed handle.
	 */
	protected function replaceConnection(\mysqli $mysqli): void
	{
		$this->mysqli = $mysqli;
		mySQL::replaceSharedConnection($mysqli);
	}

	/**
	 * Close the current mysqli handle without letting an already-closed object raise an Error.
	 */
	protected function closeConnectionSilently(): void
	{
		if(!isset($this->mysqli) || !($this->mysqli instanceof \mysqli)){
			return;
		}

		try {
			@$this->mysqli->close();
		}
		catch(\Throwable $e) {
			// The handle is already unusable. Nothing else to do here.
		}
	}

	/**
	 * Detect whether the current mysqli handle has already been closed.
	 *
	 * Accessing lightweight handle metadata is enough here; if the object is closed, PHP raises
	 * an Error before any network round-trip happens.
	 */
	protected function connectionHandleIsClosed(): bool
	{
		if(!isset($this->mysqli) || !($this->mysqli instanceof \mysqli)){
			return true;
		}

		try {
			$this->mysqli->thread_id;
			return false;
		}
		catch(\Throwable $e) {
			return true;
		}
	}

	/**
	 * Clear all object properties so the helper can be reused without leaking state from a
	 * previous query build.
	 *
	 * This is deliberately broad: the query builders accumulate a large amount of derived
	 * state while assembling SQL, and partial resets have historically been fragile.
	 */
	protected function resetVariables(): void
	{
		foreach(array_keys(get_object_vars($this)) as $var){
			unset($this->{$var});
		}
	}

	/**
	 * Return the current server-side connection thread id, if a live mysqli instance exists.
	 *
	 * Temporary tables are scoped to the underlying MySQL connection, so their metadata cache
	 * has to be keyed by thread id rather than by database name.
	 *
	 * @return int|null The current MySQL thread id, or NULL when no live connection is attached.
	 */
	private function getConnectionThreadId(): ?int
	{
		if(!isset($this->mysqli) || !($this->mysqli instanceof \mysqli)){
			return NULL;
		}

		try {
			return $this->mysqli->thread_id ?: NULL;
		}
		catch(\Throwable $e) {
			return NULL;
		}
	}

	/**
	 * Pull durable schema metadata from the session cache into the current in-memory cache.
	 *
	 * The persistent cache stores real database schemas and is shared across AJAX requests in
	 * the same PHP session. Local in-memory metadata wins on collisions because it may already
	 * contain fresher state gathered earlier in the current request.
	 */
	private function hydratePersistentSchemaCache(?string $db = NULL, ?string $table = NULL): void
	{
		$this->ensurePersistentSchemaCacheIsHydrated();

		if(!$db){
			if(self::$persistentSchemaCache){
				$this->meta = array_replace_recursive(self::$persistentSchemaCache, $this->meta ?? []);
			}

			$this->isHydrated = true;
			return;
		}

		if($table){
			if(isset(self::$persistentSchemaCache[$db][$table])){
				$this->meta[$db][$table] = self::$persistentSchemaCache[$db][$table];
			}

			$this->isHydrated = true;
			return;
		}

		if(isset(self::$persistentSchemaCache[$db])){
			$this->meta[$db] = self::$persistentSchemaCache[$db];
		}

		$this->isHydrated = true;
	}

	/**
	 * Hydrate the request-wide real-table schema cache from the fastest available source.
	 *
	 * The filesystem cache is shared by all users/FPM workers for the same configured database
	 * connection. The old session cache is used only as a migration fallback and then removed so
	 * session payloads stop carrying a copy of the full schema.
	 */
	private function ensurePersistentSchemaCacheIsHydrated(): void
	{
		if(self::$persistentSchemaCacheHydrated){
			return;
		}

		self::$persistentSchemaCache = $this->readPersistentSchemaCacheFromFile();

		if(!self::$persistentSchemaCache){
			$session_cache = $_SESSION['schema_cache']['db'] ?? NULL;
			if(is_array($session_cache)){
				self::$persistentSchemaCache = $session_cache;
				if($this->writePersistentSchemaCacheToFile(self::$persistentSchemaCache)){
					unset($_SESSION['schema_cache']['db']);
					$this->cleanupSchemaCacheSession();
				}
			}
		}
		else {
			unset($_SESSION['schema_cache']['db']);
			$this->cleanupSchemaCacheSession();
		}

		self::$persistentSchemaCacheHydrated = true;
	}

	/**
	 * Return the shared schema cache file path for the active database configuration.
	 *
	 * @return string|null
	 */
	private function getPersistentSchemaCacheFilePath(): ?string
	{
		$directory = (string)($_ENV['tmp_dir'] ?? sys_get_temp_dir());

		if(!$directory){
			return NULL;
		}

		$directory = rtrim($directory, "/\\") . DIRECTORY_SEPARATOR . "sql-schema-cache";
		$key = md5(implode("|", [
			(string)($_ENV['db_servername'] ?? ""),
			(string)($_ENV['db_username'] ?? ""),
			(string)($_ENV['db_database'] ?? ""),
			(string)self::SCHEMA_CACHE_FILE_VERSION,
		]));

		return $directory . DIRECTORY_SEPARATOR . "{$key}.cache";
	}

	/**
	 * Read the shared real-table schema cache from disk.
	 *
	 * @return array
	 */
	private function readPersistentSchemaCacheFromFile(): array
	{
		$path = $this->getPersistentSchemaCacheFilePath();

		if(!$path || !is_file($path)){
			return [];
		}

		clearstatcache(true, $path);

		if((time() - (int)filemtime($path)) > self::SCHEMA_CACHE_FILE_TTL_SECONDS){
			return [];
		}

		$handle = @fopen($path, "rb");

		if(!$handle){
			return [];
		}

		try {
			if(!flock($handle, LOCK_SH)){
				return [];
			}

			$contents = stream_get_contents($handle);
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}

		if(!$contents){
			return [];
		}

		$payload = @unserialize($contents, [
			"allowed_classes" => false,
		]);

		if(!is_array($payload) || ($payload['version'] ?? NULL) !== self::SCHEMA_CACHE_FILE_VERSION){
			return [];
		}

		return is_array($payload['schema_cache'] ?? NULL) ? $payload['schema_cache'] : [];
	}

	/**
	 * Persist the shared real-table schema cache to disk.
	 *
	 * @param array $schema_cache
	 */
	private function writePersistentSchemaCacheToFile(array $schema_cache): bool
	{
		$path = $this->getPersistentSchemaCacheFilePath();

		if(!$path){
			return false;
		}

		$directory = dirname($path);

		if(!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)){
			return false;
		}

		$payload = serialize([
			"version" => self::SCHEMA_CACHE_FILE_VERSION,
			"created_at" => time(),
			"schema_cache" => $schema_cache,
		]);
		$tmp_path = $path . "." . getmypid() . "." . str_replace(".", "", uniqid("", true)) . ".tmp";

		if(@file_put_contents($tmp_path, $payload, LOCK_EX) === false){
			return @file_put_contents($path, $payload, LOCK_EX) !== false;
		}

		if(!@rename($tmp_path, $path)){
			$written = @file_put_contents($path, $payload, LOCK_EX) !== false;
			@unlink($tmp_path);
			return $written;
		}

		return true;
	}

	/**
	 * Pull temporary-table metadata for the current connection thread into memory.
	 *
	 * Temp tables are not visible from other MySQL connections, so this cache must stay
	 * connection-scoped even though the surrounding session cache is request-spanning.
	 */
	private function hydrateTmpSchemaCache(): void
	{
		if(!$thread_id = $this->getConnectionThreadId()){
			return;
		}

		$schema_cache = $_SESSION['schema_cache']['tmp'][$thread_id] ?? NULL;
		if(!is_array($schema_cache)){
			return;
		}

		$this->meta['tmp'] = array_replace_recursive($schema_cache, $this->meta['tmp'] ?? []);
	}

	/**
	 * Persist non-temporary schema metadata back into the session cache.
	 *
	 * Temporary-table metadata is intentionally stripped before persistence because it becomes
	 * invalid as soon as the request uses a different MySQL connection.
	 */
	private function persistPersistentSchemaCache(): void
	{
		$meta = $this->meta;
		unset($meta['tmp']);

		if($meta){
			self::$persistentSchemaCache = array_replace_recursive(self::$persistentSchemaCache, $meta);
		}
		else {
			self::$persistentSchemaCache = [];
		}

		self::$persistentSchemaCacheHydrated = true;
		if($this->writePersistentSchemaCacheToFile(self::$persistentSchemaCache)){
			unset($_SESSION['schema_cache']['db']);
		}
		else if(self::$persistentSchemaCache){
			$_SESSION['schema_cache']['db'] = self::$persistentSchemaCache;
		}
		$this->cleanupSchemaCacheSession();
	}

	/**
	 * Persist temp-table metadata for the current connection thread only.
	 *
	 * This keeps temporary schemas available to other helper instances during the same request
	 * while avoiding accidental reuse by later requests that will run on a different thread id.
	 */
	private function persistTmpSchemaCache(): void
	{
		if(!$thread_id = $this->getConnectionThreadId()){
			return;
		}

		if(!empty($this->meta['tmp'])){
			$_SESSION['schema_cache']['tmp'][$thread_id] = $this->meta['tmp'];
		}
		else {
			unset($_SESSION['schema_cache']['tmp'][$thread_id]);
		}

		$this->cleanupSchemaCacheSession();
	}

	/**
	 * Invalidate part or all of the persistent schema cache for a real database.
	 *
	 * Table-level invalidation is used for normal refreshes so unrelated tables in the same
	 * schema keep their cached metadata. Database-level invalidation remains available for the
	 * few call sites that genuinely need a clean reload.
	 *
	 * @param string      $db    Database name whose cached metadata should be invalidated.
	 * @param string|null $table Optional table name to invalidate inside the database.
	 */
	private function invalidatePersistentSchemaCache(string $db, ?string $table = NULL): void
	{
		if($table){
			unset($this->meta[$db][$table]);
			unset(self::$persistentSchemaCache[$db][$table]);
			unset($_SESSION['schema_cache']['db'][$db][$table]);

			if(empty($this->meta[$db])){
				unset($this->meta[$db]);
			}
			if(empty(self::$persistentSchemaCache[$db])){
				unset(self::$persistentSchemaCache[$db]);
			}
			if(empty($_SESSION['schema_cache']['db'][$db])){
				unset($_SESSION['schema_cache']['db'][$db]);
			}
		}
		else {
			unset($this->meta[$db]);
			unset(self::$persistentSchemaCache[$db]);
			unset($_SESSION['schema_cache']['db'][$db]);
		}

		if(!$this->writePersistentSchemaCacheToFile(self::$persistentSchemaCache) && self::$persistentSchemaCache){
			$_SESSION['schema_cache']['db'] = self::$persistentSchemaCache;
		}
		$this->cleanupSchemaCacheSession();
	}

	/**
	 * Clear all schema metadata caches so the next array-built SQL query reloads fresh metadata.
	 *
	 * This is intentionally broad and is used only as a one-time recovery path after MySQL
	 * reports an unknown column. At that point the safest assumption is that cached schema
	 * metadata may have survived a manual/deploy-time DDL change.
	 */
	protected function invalidateAllSchemaCaches(): void
	{
		$this->meta = [];
		self::$persistentSchemaCache = [];
		self::$persistentSchemaCacheHydrated = true;
		self::$missingColumnRefreshAttempts = [];

		unset($_SESSION['schema_cache']);

		if($path = $this->getPersistentSchemaCacheFilePath()){
			if(is_file($path)){
				@unlink($path);
			}
		}
	}

	/**
	 * Determine whether a SQL error may have been caused by stale column metadata.
	 *
	 * @param \Throwable $e
	 *
	 * @return bool
	 */
	protected function isMissingColumnSchemaError(\Throwable $e): bool
	{
		$message = $e->getMessage();

		return (int)$e->getCode() === 1054
			|| stripos($message, "Unknown column") !== false
			|| stripos($message, "Column not found") !== false
			|| stripos($message, "doesn't have any columns allocated") !== false
			|| stripos($message, "does not have any columns allocated") !== false;
	}

	/**
	 * Invalidate cached metadata for temporary tables on the current connection thread.
	 *
	 * @param string|null $table Optional temp-table name to invalidate. When omitted, the
	 *                           entire temp-table cache for the current thread is removed.
	 */
	private function invalidateTmpSchemaCache(?string $table = NULL): void
	{
		$thread_id = $this->getConnectionThreadId();

		if($table){
			unset($this->meta['tmp'][$table]);
			if($thread_id){
				unset($_SESSION['schema_cache']['tmp'][$thread_id][$table]);
				if(empty($_SESSION['schema_cache']['tmp'][$thread_id])){
					unset($_SESSION['schema_cache']['tmp'][$thread_id]);
				}
			}

			if(empty($this->meta['tmp'])){
				unset($this->meta['tmp']);
			}
		}
		else {
			unset($this->meta['tmp']);
			if($thread_id){
				unset($_SESSION['schema_cache']['tmp'][$thread_id]);
			}
		}

		$this->cleanupSchemaCacheSession();
	}

	/**
	 * Remove empty schema-cache branches from the session payload.
	 *
	 * This keeps the session structure compact and avoids leaving behind empty `db` / `tmp`
	 * arrays that would otherwise make debugging cache state harder.
	 */
	private function cleanupSchemaCacheSession(): void
	{
		if(empty($_SESSION['schema_cache']['db'])){
			unset($_SESSION['schema_cache']['db']);
		}

		if(empty($_SESSION['schema_cache']['tmp'])){
			unset($_SESSION['schema_cache']['tmp']);
		}

		if(empty($_SESSION['schema_cache'])){
			unset($_SESSION['schema_cache']);
		}
	}

	/**
	 * Ensure a usable MySQL connection exists before issuing a metadata query.
	 *
	 * Metadata reads are less latency-sensitive than the normal query path, so this method
	 * does an explicit liveness probe and bounded retry loop only when a cache miss forces us
	 * to talk to `INFORMATION_SCHEMA` or `SHOW COLUMNS`.
	 *
	 * @param string $db Database name used only for error context.
	 *
	 * @throws \Exception When the connection cannot be re-established after repeated retries.
	 */
	private function ensureMetadataConnection(string $db): void
	{
		$sleep = 0;
		$connected = false;

		if($this->mysqli instanceof \mysqli){
			try {
				$this->mysqli->query('DO 1');
				$connected = true;
			}
			catch(\mysqli_sql_exception $e) {
				$connected = false;
			}
		}

		if($connected){
			return;
		}

		do {
			if($sleep > 0){
				// Back off progressively so a struggling server gets a brief recovery window.
				sleep($sleep);

				if(str::isDev()){
					Log::getInstance()->info([
						'message' => "Slept for {$sleep} seconds while waiting for a new MySQL connection.",
					], true);
				}
			}

			try {
				$this->replaceConnection(mySQL::getNewConnection());

				// Verify the replacement connection works before carrying on.
				$this->mysqli->query('DO 1');

				return;
			}
			catch(\Throwable $e) {
				$sleep++;

				if($sleep >= 10){
					throw new \Exception(
						"Tried 10 times without luck reconnecting to the MySQL server while getting metadata of the {$db} db.",
						0,
						$e
					);
				}
			}
		} while(true);
	}

	/**
	 * Given a database name (string) and a table array or string,
	 * define the main table parameters and store them in the $this->table array.
	 *
	 * @param string|null  $db
	 * @param string|array $table
	 * @param string|null  $id
	 * @param bool|null    $include_removed
	 * @param mixed|null   $count
	 */
	protected function setTable(?string $db, $table, ?string $id = NULL, ?bool $include_removed = NULL, $count = NULL): void
	{
		# If the main table is a sub-query, handle it slightly differently
		if(is_array($table) && $table['sub_query']){
			$this->table = $this->getTable($table['db'], $table['table'], $id, true, $count);
			$select = new Select($this->mysqli);
			$this->table['sub_query'] = $select->select($table, true);
			$this->table['include_removed'] = $include_removed;
			$this->table['columns'] = $select->getAllColumns();
		}

		# If the main table is NOT a sub-query (most common)
		else {
			$this->table = $this->getTable($db, $table, $id, $include_removed, $count);
		}

		# Add the main table to the alias list
		$this->table_aliases_in_use[$this->table['alias']] += 1;
	}

	/**
	 * Given a database name (string) and a table array or string,
	 * returns a table array. Doesn't check if any of the values are legit.
	 * A table array contains the following child keys:
	 *
	 * - name, the name of the table
	 * - alias, the table alias
	 * - db, the database of the table
	 * - id, the table ID column name
	 * - include_removed, whether we should include removed columns (default is to exclude them)
	 * - is_tmp, if the table is a tmp table, set to TRUE
	 * - is_cte, if the table is a CTE, set to TRUE
	 *
	 * All the values can be given.
	 *
	 * @param string|null $db
	 * @param             $table
	 * @param string|null $id
	 * @param bool|null   $include_removed
	 * @param null        $count
	 *
	 * @return array
	 */
	protected function getTable(?string $db, $table, ?string $id, ?bool $include_removed, $count = NULL): array
	{
		# Get the database
		$db = $db ?: $_ENV['db_database'];
		//If no database name is given, use the default one

		# Get the table name
		if(is_string($table)){
			//if the table name is a string
			$name = $table;
		}

		else if(str::isAssociativeArray($table)){
			//if the table is an associative array
			extract($table);
			//This can override the db name
		}

		else {
			//if table was not supplied or is in an unrecognisable format
			Log::getInstance()->error([
				"message" => str::pre(str::backtrace(true)),
			]);
			throw new mysqli_sql_exception("No table name was given.");
		}

		if($this->tableExists($db, $name)){
			$array["db"] = str::i($db);
			//The database name can also be in the table array, will override the explicitly given db name
		}

		else if($is_tmp || $this->ctes[$name]){
			//if the table is a tmp table or is s CTE, set the db to NULL
			$array["db"] = NULL;

			# Set if the table is a temporary table
			$array['is_tmp'] = $is_tmp;

			# Set if the table is a CTE
			$array['is_cte'] = (bool)$this->ctes[$name];

			$include_removed = true;
		}

		else {
			$array["db"] = str::i($db);
			//The database name can also be in the table array, will override the explicitly given db name
		}

		$array["name"] = str::i($name);
		// The table name is the table name, cleaned up

		$array["alias"] = $alias ?: $this->getTableAlias($array["db"], $array["name"]);
		// If an alias is explicitly set, use it

		$array["id_col"] = $id_col ? str::i($id_col) : "{$array["name"]}_id";
		//The table ID columns (optional, default is just the table name suffixed with _id)

		$array["id"] = str::i($id);
		//If only this one ID value is to be extracted

		$array["include_removed"] = $include_removed;
		//A boolean flag that determines whether we should ignore removed ("removed IS NULL") or include them

		$array["count"] = $count;
		//A boolean flag or string column name that determines whether we should ignore all columns and just a straight COUNT(*)

		return $array;
	}

	/**
	 * Get the table SQL string.
	 * Optionally, if the table is a sub query, return the string
	 * with the subquery.
	 * Used by SELECT and DELETE
	 *
	 * @param string|null $sub_query
	 *
	 * @return string
	 */
	protected function getTableSQL(?string $sub_query = NULL): string
	{
		#If the main table is a sub-query
		if($this->table['sub_query']){
			$this->table['sub_query'] = str_replace("\r\n", "\r\n\t", $this->table['sub_query']);
			return "FROM (\r\n\t{$this->table['sub_query']}\r\n) AS `{$this->table['alias']}`";
		}

		# If the main table is a sub-query in the given context
		if($sub_query){
			$sub_query = str_replace("\r\n", "\r\n\t", $sub_query);
			return "FROM (\r\n\t{$sub_query}\r\n) AS `{$this->table['alias']}`";
		}

		# TMP tables and CTEs don't need a database name
		if($this->table['is_tmp'] || $this->table['is_cte']){
			return "FROM `{$this->table['name']}` AS `{$this->table['alias']}`";
		}

		return "FROM `{$this->table['db']}`.`{$this->table['name']}` AS `{$this->table['alias']}`";
	}

	/**
	 * Takes a valid mySQL database and table name and returns an alias.
	 * The alias is the table name prefixed with the DB name, if it's different
	 * from that of the main table.
	 *
	 * @param string|null $db
	 * @param string      $table
	 *
	 * @return string An alphanumeric string, not enclosed in SQL quotation marks
	 */
	protected function getTableAlias(?string $db, string $table)
	{
		# Clean up table name for alias purposes
		# The assumption here is that the table name contains at least one alphanumeric character.
		$table = preg_replace("/[^A-Za-z0-9_\-]/", '', $table);

		if($db != $_ENV['db_database']){
			//if the table is NOT the same as the main database

			$table = $this->getDbAndTableString($db, $table);
			//prefix the table name with the database name and separate them with the db-table separator
		}

		return $table;
	}

	/**
	 * Given a database and a table name, fuse them together and add the separator.
	 *
	 * @param string $db
	 * @param string $table
	 *
	 * @return string
	 */
	protected function getDbAndTableString(?string $db, string $table): string
	{
		# If no DB is given, don't use it in the string
		if(!$db){
			return $table;
		}
		return $db . self::DB_TABLE_SEPARATOR . $table;
	}

	/**
	 * Sets all joins of a given type (STRAIGHT, INNER, LEFT, etc)
	 *
	 * @param string $type
	 * @param        $j
	 */
	protected function setJoins(string $type, $j): void
	{
		if(!$j){
			return;
		}

		if(str::isAssociativeArray($j)){
			$joins[] = $j;
		}
		else if(str::isNumericArray($j)){
			$joins = $j;
		}
		else if(is_string($j)){
			$joins[] = ["table" => $j];
		}
		else {
			// If it's not a valid join, ignore it
			return;
		}

		foreach($joins as $join){
			$this->setJoin($type, $join);
		}
	}

	/**
	 * Sets a single join.
	 *
	 * @param string $type The type of join
	 * @param mixed  $a    The join data
	 */
	protected function setJoin(string $type, $a): void
	{
		if(str::isAssociativeArray($a)){
			//most commonly
			extract($a);
		}
		else if(str::isNumericArray($a)){
			//shouldn't happen, but just in case
			foreach($a as $join){
				$this->setJoin($type, $join);
			}
			return;
		}
		else if(is_string($a)){
			//If the whole join is just the name of a table
			$table = $a;
		}
		else {
			//Otherwise, not sure what to do with this join
			throw new mysqli_sql_exception("An incomprehensible join was passed: " . print_r($a, true));
		}

		# If the joined table is a sub-query
		if($sub_query){
			$select = new Select($this->mysqli);
			$sub_query = $select->select($a, true);
			$include_removed = true;
			$order_by = NULL;
		}

		# Generate the table array (needs to be done first, as the array is used by everyone else)
		$table = $this->getTable($db, $table, $id, $include_removed, $count);

		# Verify all the details are correct
		$this->verifyTableArray($table);

		# Set the parent table prefix to the alias, if required
		$this->setParentTableAliasPrefix($table, $on, $on_or);

		# Get join conditions (needs to come before the columns)
		$on_conditions = $this->getOnConditions($table, $on, $on_or);

		# Get columns
		$columns = $this->getColumns($table, $columns, $include_meta);

		# Get join where conditions
		$where_conditions = $this->getWhereConditions($table, $where, $or);

		# Get order by conditions
		$order_by_conditions = $this->getOrderBy($table, $columns, $order_by);

		$this->join[$type][] = [
			"sub_query" => $sub_query,
			"table" => $table,
			"columns" => $columns,
			"on" => $on_conditions,
			"where" => $sub_query ? NULL : $where_conditions,
			"order_by" => $order_by_conditions,
		];
	}

	/**
	 * Formats the entire column key value.
	 *
	 * @param array             $table
	 * @param array|string|null $c
	 * @param bool|null         $include_meta
	 *
	 * @return array|array[]|null
	 */
	protected function getColumns(array $table, $c, ?bool $include_meta = NULL): ?array
	{
		# A request for a count will override any other column requirements
		if(($columns = $this->generateCountColumn($table)) !== NULL){
			return $columns;
		}

		# Columns can be ignored all together
		else if($c === false){
			return NULL;
		}

		# If the column requested is in string form
		if(is_string($c)){
			$cols[] = $c;
		}

		# If one of many columns are requested as an array
		else if(is_array($c)){
			$cols = $c;
		}

		# If no columns have explicitly been requested, the expectation is that all columns are returned
		else {
			$cols = $this->getAllTableColumns($table, $include_meta);
		}

		foreach($cols as $key => $val){
			# If all columns are to be included, you can pass a simple wildcard
			if($val === "*"){
				foreach($this->getAllTableColumns($table, $include_meta) as $col){
					$columns[] = $this->getColumn($table, $key, $col);
				}
				continue;
			}

			$columns[] = $this->getColumn($table, $key, $val);
		}

		return $columns;
	}

	/**
	 * If all columns are to be ignored and only a simple count offered
	 *
	 * @param $table
	 *
	 * @return array|null
	 */
	protected function generateCountColumn($table): ?array
	{
		if(!$this->table['count']){
			//if there is no count required
			return NULL;
		}

		if($table['alias'] != $this->table['alias']){
			//if this isn't the main table (the only table that can request a count)
			return [];
		}

		return [[
			"agg" => "COUNT",
			"table_alias" => $this->table['alias'],
			# The count key could include the key to do the countable on
			"name" => is_string($this->table['count']) ? $this->table['count'] : $this->table["id_col"],
			"alias" => "C",
			"distinct" => true,
		]];
	}

	/**
	 * Formats a single column key-val pair.
	 * Returns an array with $column data with the following keys:
	 *  - `table_alias`, needs to be prefixed before the column
	 *  - `name`, column name
	 *  - `alias`, column alias, to be used at top in the SELECT statement
	 *  - `agg`, optional aggregate function that needs wrap around the name
	 *
	 * @param array $table
	 * @param       $col_alias
	 * @param       $col
	 *
	 * @return array|null
	 */
	protected function getColumn(array $table, $col_alias, $col): ?array
	{
		if($this->isGroupConcat($col)){
			return $this->formatGroupConcatCol($table, $col_alias, $col);
		}

		# "c" => ["count", "last_name"] (Aggregate functions)
		if(is_array($col) && (count($col) == 2) && $this->isAggregateFunction($col[0])){
			# Break it open
			[$agg, $col] = $col;

			# Format the aggregate function
			$agg = strtoupper($agg);
		}

		# "c" => ["length", "last_name"] (mySQL functions)
		if(is_array($col) && (count($col) == 2) && $this->isMySqlFunction($col[0])){
			# Break it open
			[$func, $col] = $col;

			# Format the function
			$func = strtoupper($func);
		}

		# "alias" => ["calculation or string"]
		if(is_array($col) && (count($col) == 1 && is_string(reset($col)))){
			return [
				"alias" => is_string($col_alias) ? $col_alias : NULL,
				"string" => reset($col),
			];
		}

		# If the $col value is still an array, ignore it
		if(is_array($col)){
			return NULL;
		}

		# Ensure the column exists
		if(!$this->columnExists($table, $col)){
			return NULL;
		}

		# Get the alias
		$col_alias = $this->generateColumnAlias($table, $col_alias, $col);

		if($func){
			return [
				"string" => "{$func}(`{$col}`)",
				"alias" => $col_alias,
			];
		}

		return [
			"table_alias" => $table['alias'],
			"name" => $col,
			"alias" => $col_alias,
			"agg" => $agg,
			"json" => $this->isColumnJson($table, $col),
			# Encrypted at rest, decrypted by Select after the query (aggregates are left alone)
			"oauth_secret" => !$agg && OAuthTokenCipher::isSecretColumn($table['name'] ?? NULL, $col),
		];
	}

	/**
	 * Encrypts the oauth_token secret columns (`token`, `refresh_token`) in
	 * an INSERT/UPDATE set array, if the main table is `oauth_token`.
	 *
	 * This is the single write-side choke point for those columns. It must run
	 * before Grow, so that any column growth is sized for the ciphertext.
	 *
	 * Accepts both a single (associative) row and a numeric array of rows.
	 * Raw SQL SET strings (numeric keys with string values) are left alone, and
	 * cannot be used to set these columns.
	 *
	 * @param array|null $set
	 *
	 * @return array|null
	 * @throws \RuntimeException If the encryption key is missing
	 */
	protected function encryptOAuthTokenSecrets(?array $set): ?array
	{
		if(!$set || ($this->table['name'] ?? NULL) !== OAuthTokenCipher::TABLE){
			return $set;
		}

		$encrypt_row = function(array $row): array{
			foreach($row as $col => $val){
				if(is_string($col) && OAuthTokenCipher::isSecretColumn(OAuthTokenCipher::TABLE, $col)){
					$row[$col] = OAuthTokenCipher::encrypt($val);
				}
			}
			return $row;
		};

		# A numeric array of rows (multi-row INSERT)
		if(str::isNumericArray($set)){
			foreach($set as $id => $row){
				if(is_array($row)){
					$set[$id] = $encrypt_row($row);
				}
			}
			return $set;
		}

		# A single row
		return $encrypt_row($set);
	}

	/**
	 * Decrypts the oauth_token secret columns in a flat (pre-normalisation)
	 * result set. This is the single read-side choke point for those columns,
	 * covering both direct selects and joins onto the `oauth_token` table.
	 *
	 * Legacy plaintext values are passed through unchanged.
	 *
	 * @param array|null $rows
	 * @param array|null $columns The columns of the query (from getAllColumns())
	 *
	 * @throws \RuntimeException If an encrypted value cannot be decrypted
	 */
	protected function decryptOAuthTokenSecrets(?array &$rows, ?array $columns): void
	{
		if(!$rows || !$columns){
			return;
		}

		$secret_columns = [];
		foreach($columns as $column){
			if(!empty($column['oauth_secret'])){
				$secret_columns[] = $column['alias'] ?: $column['name'];
			}
		}

		if(!$secret_columns){
			return;
		}

		foreach($rows as $id => $row){
			foreach($secret_columns as $col_name){
				if(is_array($row) && array_key_exists($col_name, $row)){
					$rows[$id][$col_name] = OAuthTokenCipher::decrypt($row[$col_name]);
				}
			}
		}
	}

	/**
	 * Confirms whether a column data type is JSON or not.
	 *
	 * @param array  $table
	 * @param string $col
	 *
	 * @return bool
	 */
	protected function isColumnJson(array $table, string $col): bool
	{
		return $this->getTableMetadata($table)[$col]["DATA_TYPE"] == "json";
	}

	/**
	 * The current batch of recognised JSON functions
	 */
	const JSON_FUNCTIONS = [
		"JSON",
		"JSON_ARRAY_APPEND",
		"JSON_OVERLAPS",
		"JSON_CONTAINS",
		"JSON_EXTRACT",
	];

	/**
	 * Checks to see if the given string is a mySQL JSON function.
	 *
	 * - `JSON_CONTAINS` should be used to search for VALUES.
	 * - `JSON_EXTRACT` should be used to search for KEYS.
	 *
	 * @param string $function
	 *
	 * @return bool|NULL
	 */
	protected function isJsonFunction($function): bool
	{
		if(!is_string($function)){
			//if it's not even a string, it's definitely not a JSON function
			return false;
		}

		# The current batch of accepted JSON functions
		return in_array(strtoupper($function), self::JSON_FUNCTIONS);
	}

	protected function formatGroupConcatCol(array $table, ?string $col_alias, array $col): ?array
	{
		[$agg, $a] = $col;
		$sql = new Select($this->mysqli);
		return $sql->groupConcat($table, $col_alias, $a);
	}

	/**
	 * Is the column a group_concat column?
	 * If it is, it should be in the form of ["GROUP_CONCAT", "column"]
	 *
	 * @param array|string|null $col
	 *
	 * @return bool
	 */
	protected function isGroupConcat($col): bool
	{
		return is_array($col) && (count($col) == 2) && (strtoupper($col[0]) == "GROUP_CONCAT");
	}

	/**
	 * Generates a column alias for a column.
	 * If one is given (that is not numeric), it will be used instead.
	 *
	 * @param array       $table
	 * @param string|null $alias
	 * @param string      $col
	 *
	 * @return string
	 */
	protected function generateColumnAlias(array $table, ?string $alias, string $col): ?string
	{
		# If the user has given an alias, use it
		if($alias && !is_numeric($alias)){
			return str::i($alias);
		}

		if($table['alias'] == $this->table['alias']){
			//if this is the main table, no need for an alias
			return NULL;
		}

		return $table['alias'] . self::TABLE_COL_SEPARATOR . $col;
	}

	/**
	 * Returns all the columns of a given table.
	 * Will exclude the meta columns (created/by, updated/by, removed/by) unless
	 * explicitly told to include them.
	 *
	 * @param array     $table
	 * @param bool|null $include_meta
	 *
	 * @return array|null
	 * @throws Exception
	 */
	protected function getAllTableColumns(array $table, ?bool $include_meta = NULL): ?array
	{
		if($include_meta){
			return array_keys($this->getTableMetadata($table, false, true));
		}

		return array_filter(array_keys($this->getTableMetadata($table, false, true)), function($column){
			return !in_array($column, $this->meta_columns);
		});

	}

	const SQL_AGGREGATE_FUNCTIONS = [
		"AVG",
		"BIT_AND",
		"BIT_OR",
		"BIT_XOR",
		"COUNT",
		"GROUP_CONCAT",
		"JSON_ARRAYAGG",
		"JSON_OBJECTAGG",
		"MAX",
		"MIN",
		"STD",
		"STDDEV",
		"STDDEV_POP",
		"STDDEV_SAMP",
		"SUM",
		"VAR",
		"VARP",
		"VARIANCE",
	];

	/**
	 * Boolean check to ensure the function is an aggregate function.
	 *
	 * @param string $function
	 *
	 * @return bool
	 */
	protected function isAggregateFunction(string $function): bool
	{
		return in_array(strtoupper($function), self::SQL_AGGREGATE_FUNCTIONS);
	}

	/**
	 * Boolean check to ensure the function is a mySQL function.
	 *
	 * @param string $function
	 *
	 * @return bool
	 */
	protected function isMySqlFunction(string $function): bool
	{
		return in_array(strtoupper($function), ["ASCII", "BIN", "BIT_LENGTH", "CHAR", "CHAR_LENGTH", "CHARACTER_LENGTH", "CONCAT", "CONCAT_WS", "ELT", "EXPORT_SET", "FORMAT", "FROM_BASE64", "HEX", "INSTR", "LCASE", "LEFT", "LENGTH", "LOCATE", "LOWER", "LPAD", "LTRIM", "MAKE_SET", "MID", "OCT", "OCTET_LENGTH", "ORD", "POSITION", "REGEXP_INSTR", "REGEXP_LIKE", "REGEXP_REPLACE", "REGEXP_SUBSTR", "REPEAT", "REPLACE", "REVERSE", "RIGHT", "RPAD", "RTRIM", "SOUNDEX", "SPACE", "SUBSTR", "SUBSTRING", "SUBSTRING_INDEX", "TO_BASE64", "TRIM", "UCASE", "UNHEX", "UPPER", "WEIGHT_STRING"]);
	}

	/**
	 * Sets the where conditions for the main table.
	 * Used by SELECT and UPDATE queries.
	 *
	 * @param array|null $where
	 * @param array|null $or
	 */
	protected function setWhere(?array $where, ?array $or): void
	{
		$this->where = $this->getWhereConditions($this->table, $where, $or);
	}

	/**
	 * Returns an array of where AND and OR conditions.
	 * The $and and $or values have to be in array form.
	 * Used by SELECT and UPDATE queries.
	 *
	 * @param array      $table
	 * @param array|null $and
	 * @param array|null $or
	 *
	 * @return array
	 */
	protected function getWhereConditions(array $table, ?array $and, ?array $or): ?array
	{
		# Unless we're explicitly including removed, remove them
		if(!$table['include_removed']){
			$conditions["and"][] = "`{$table['alias']}`.`removed` IS NULL";
		}
		//This could potentially be limited to the main table only

		# If a particular ID has been asked for
		if($table['id']){
			$conditions["and"][] = "`{$table['alias']}`.`{$table["id_col"]}` = '{$table['id']}'";

			# Collecting all tables that have where clauses
			$this->setTableAliasWithWhere([$table['alias']]);
		}

		if(is_array($and)){
			$conditions['and'] = array_filter(array_merge($conditions['and'] ?: [], $this->recursiveWhere($table, "AND", $and, true)));
		}

		if(is_array($or)){
			$conditions['or'] = array_filter(array_merge($conditions['or'] ?: [], $this->recursiveWhere($table, "OR", $or, true)));
		}
		return $conditions;
	}

	/**
	 * EXPERIMENTAL
	 *
	 * Allows for infinite nested AND/ORs.
	 *
	 * May collide with value comparisons that can be arrays.
	 *
	 * @param array  $table
	 * @param string $glue
	 * @param array  $array
	 *
	 * @return array
	 */
	protected function recursiveWhere(array $table, string $glue, array $array, ?bool $where = NULL): array
	{
        $outer = [];
		foreach($array as $key => $val){

			# Goes deeper if required
			if(is_int($key) && (str::isAssociativeArray($val) || (is_array($val) && array_filter($val, "is_array") === $val))){
				//if the val is an array that leads us to further recursion
				$opposite_glue = $glue == "AND" ? "OR" : "AND";
				if($inner = array_filter($this->recursiveWhere($table, $opposite_glue, $val, $where))){
					//If that actually resulted in anything
					$outer[] = "(" . implode(" {$opposite_glue} ", $inner) . ")";
				}
				continue;
			}

			# Where the actual where string is created
			$outer[] = $this->getValueComparison($table, $key, $val, $where);
		}

		return $outer;
	}

	/**
	 * Given a table array and on and/or or conditions,
	 * creates an array with "and" and "or" keys where each child is a condition.
	 *
	 * @param array      $table
	 * @param            $and
	 * @param array|null $or
	 *
	 * @return array
	 */
	protected function getOnConditions(array $table, $and, ?array $or): ?array
	{
		if(is_array($or)){
			$conditions['or'] = array_filter($this->recursiveWhere($table, "OR", $or));

		}

		if(is_array($and)){
			$conditions['and'] = array_filter($this->recursiveWhere($table, "AND", $and));
		}

		else if(is_string($and)){
			/**
			 * If the $on is a string, it's assumed to be
			 * the name of a column that exists in both
			 * the joined table and the main table.
			 */
			if($this->columnExists($table, $and)
				&& $this->columnExists($this->table, $and)){
				$conditions["and"][] = "`{$table['alias']}`.`$and` = `{$this->table['alias']}`.`$and`";
			}
		}

		if(!$and && !$conditions){
			/**
			 * if there is no $on, *AND* there are no OR conditions,
			 * it's assumed that the join is on the main table's ID column,
			 * if it exists in both tables.
			 */
			if($this->columnExists($table, $this->table["id_col"])){
				//if the joined table also has a column the same name as the main table's ID column
				$conditions["and"][] = "`{$table['alias']}`.`{$this->table["id_col"]}` = `{$this->table['alias']}`.`{$this->table["id_col"]}`";
			}
		}

		# Unless we're explicitly including removed, remove them (this has to be placed after the above if() statement to not influence it)
		if(!$table['include_removed']){
			$conditions["and"][] = "`{$table['alias']}`.`removed` IS NULL";
			/**
			 * The removed is null condition has to be on the join,
			 * and NOT on the WHERE, except for on the main table
			 * otherwise counts will be screwed.
			 */
		}

		return $conditions;
	}

	/**
	 * Prefixes a parent table alias to a table alias, if required.
	 * If the alias is already in use by another table, it will
	 * add a number suffix to the alias. This can be overridden,
	 * if a custom alias with a parent prefix has been included.
	 *
	 * @param            $table
	 * @param            $and
	 * @param array|null $or
	 */
	protected function setParentTableAliasPrefix(&$table, $and, ?array $or): void
	{
		# If the table alias already includes ".", assume the user knows what they're doing
		if(count(explode(".", $table['alias'])) > 1){
			return;
		}

		# OR conditions have to be an array because we're comparing at least two options
		if(is_array($or)){
			$parent_alias = $this->getParentAliasFromOnConditions($or);
		}

		# AND conditions can be an array or string
		if(is_array($and)){
			$parent_alias = $this->getParentAliasFromOnConditions($and);
		}

		else if(is_string($and)){
			$parent_alias = $this->table['alias'];
		}

		# If no conditions have been explicitly mentioned
		if(!$and && !$or){
			$parent_alias = $this->table['alias'];
		}

		# If no parent alias can be found (main table)
		if(!$parent_alias){
			return;
		}

		# Ensure the alias exists
		if(!$tbl = $this->tableAliasExists($parent_alias)){
			throw new Exception("The <code>{$parent_alias}</code> table alias cannot be found. This is either because you're referencing a table that doesn't exist or doesn't exist yet. Order matters in the join array.");
			// more useful than a mysql exception because it includes a backtrace
		}

		# Update the $parent_alias because at times a prefix may have been added
		$parent_alias = $tbl['alias'];

		# For reference, add the parent alias
		$table['parent_alias'] = $parent_alias;

		# If a parent table exists, prefix the alias with it, unless the parent is the main table
		if($parent_alias && ($parent_alias != $this->table['alias'])){
			$table['alias'] = "{$parent_alias}.{$table['alias']}";
		}

		# If the table alias has been used before, increase the count
		$this->table_aliases_in_use[$table['alias']] += 1;

		if($this->table_aliases_in_use[$table['alias']] == 1){
			//If this is the first table, omit the number suffix
			return;
		}

		# If this is table 2, 3, n, add the number as a suffix
		$table['alias'] = str::addNumberSuffix($table['alias'], $this->table_aliases_in_use[$table['alias']]);
	}

	/**
	 * Given a set of conditions, return the FIRST reference to a parent table.
	 * By parent table is meant the table this table joins on.
	 *
	 * @param array $conditions
	 *
	 * @return string|null Returns the ALIAS, not the name. Or NULL if the table doesn't have one
	 */
	protected function getParentAliasFromOnConditions(array $conditions): ?string
	{
		foreach($conditions as $col => $val){
			# "col" => ["tbl_alias", "tbl_col"]
			if(is_string($col) && is_array($val) && (count($val) == 2) && array_filter($val, "is_string") === $val){
				[$tbl_alias, $tbl_col] = $val;
				return $tbl_alias;
			}

			# ["col", "eq", "tbl_alias", "tbl_col"]
			if(is_numeric($col) && is_array($val) && (count($val) == 4) && array_filter($val, "is_string") === $val){
				[$col, $eq, $tbl_alias, $tbl_col] = $val;
				return $tbl_alias;
			}

			# "col" => ["db", "name", "col"]
			if(is_string($col) && is_array($val) && (count($val) == 3 && array_filter($val, "is_string") === $val)){
				[$tbl_db, $tbl_name, $tbl_col] = $val;
				return $this->getDbAndTableString($tbl_db, $tbl_name);
			}
		}

		return NULL;
	}

	/**
	 * Collecting all tables and parent tables with children that have where clauses
	 *
	 * @param array|null $tableAliasWithWhere
	 */
	protected function setTableAliasWithWhere(?array $tableAliasWithWhere): void
	{
		if(!$tableAliasWithWhere){
			return;
		}
		foreach($tableAliasWithWhere as $table){
			$this->tableAliasWithWhere[$table] = $table;
		}
	}

	/**
	 * Returns an array of tables that have where clauses,
	 * or their children have where clauses (and the parent
	 * table just acts as a link).
	 *
	 * @return array|null
	 */
	protected function getTableAliasWithWhere(): ?array
	{
		if(!$this->tableAliasWithWhere){
			return NULL;
		}

		$tables = [];

		foreach($this->tableAliasWithWhere as $alias){
			# Get the alias
			$tables[$alias] = $alias;

			# Get any sections (link tables) that this alias may contain
			$sections = explode(".", $alias);

			# While there are sections, pop a link table, and add to the list
			while($sections) {
				$alias = implode(".", $sections);
				$tables[$alias] = $alias;
				array_pop($sections);
			}
		}

		# CTEs are treated as tables with a WHERE clause
		if($this->ctes){
			foreach($this->ctes as $alias => $cte){
				$tables[$alias] = $alias;
			}
		}

		return $tables;
	}

	/**
	 * Collecting all tables and parent tables with children that have order clauses
	 *
	 * @param string|null $tableAliasWithOrder
	 */
	protected function setTableAliasWithOrder(?string $tableAliasWithOrder): void
	{
		if(!$tableAliasWithOrder){
			return;
		}

		$this->tableAliasWithOrder[$tableAliasWithOrder] = $tableAliasWithOrder;
	}

	/**
	 * Returns an array of tables that have order clauses,
	 * or their children have order clauses (and the parent
	 * table just acts as a link).
	 *
	 * @return array|null
	 */
	protected function getTableAliasWithOrder(): ?array
	{
		if(!$this->tableAliasWithOrder){
			return NULL;
		}
		$tables = [];
		foreach($this->tableAliasWithOrder as $alias){
			$tables[$alias] = $alias;
			foreach(explode(".", $alias) as $section){
				$tables[$section] = $section;
			}
		}
		return $tables;
	}

	/**
	 * Combined both the where and order by aliases.
	 *
	 * @return array|null
	 */
	protected function getTableAliasWithWhereAndOrder(): ?array
	{
		return array_merge($this->getTableAliasWithWhere() ?: [], $this->getTableAliasWithOrder() ?: []);
	}

	/**
	 * Formats a range of value comparisons and returns them as strings.
	 * The following formats are all accepted:
	 * <code>
	 * "col = 'val'",
	 * ["col", "=", "val"],
	 * ["col", "IN", [1, 2,3]]
	 * ["col", ">", "alias", "col"],
	 * ["col", "BETWEEN", 1, 3],
	 * "col" => "val",
	 * "col" => ["alias", "col"]
	 * </code>
	 *
	 * @param array     $table
	 * @param mixed     $col
	 * @param mixed     $val
	 * @param bool|null $where If set, signals that this method was called for a WHERE clause, not an ON
	 *
	 * @return string|null
	 */
	protected function getValueComparison(array $table, $col, $val, ?bool $where = NULL): ?string
	{
		# "db.table.col = 'complete comparison'"
		if(is_numeric($col) && is_string($val)){
			/**
			 * If $col is numeric, meaning it doesn't contain
			 * a string (column name), and $val is a string,
			 * assume $val is a complete comparison
			 */

			if($where){
				# Collecting all tables and parent tables with children that have where clauses
				$this->setTableAliasWithWhere([$table['alias']]);
			}

			return $val;

		}

		else if($this->getJsonWhere($table, $col, $val)){
			return $this->getJsonWhere($table, $col, $val);
		}

		# "col" => ["tbl_alias", "tbl_col"]
		else if(is_string($col) && is_array($val) && (count($val) == 2)){
			$counterparty_table = [
				"alias" => $val[0],
				"col" => $val[1],
			];

			return $this->getCounterpartyValString($table, $col, $counterparty_table, $where);
		}

		# "col" => ["db", "name", "col"], (optionally) "FUNC(", ")"]
		else if(is_string($col) && is_array($val) && in_array(count($val), [3, 4, 5])){
			$counterparty = [
				"db" => $val[0],
				"name" => $val[1],
				"col" => $val[2],
				"pre" => $val[3],
				"post" => $val[4],
			];

			return $this->getCounterpartyValString($table, $col, $counterparty, $where);
		}

		# ["col", "=", "val"] or ["col", "IN", [1, 2,3]] or ["col", eq (except "IN" and "NOT IN"), ["db", "table", "col"]]
		else if(is_numeric($col) && is_array($val) && (count($val) == 3)){
			[$col, $eq, $val] = $val;

			# Clean up the col string
			$col = $this->getColFromColString($col);

			# Ensure the join table column exists
			if(!$this->columnExists($table, $col)){
				return NULL;
			}

			# Ensure comparison operator is valid
			if(!$this->isValidComparisonOperator($eq)){
				return NULL;
			}

			# Ensure correct comparison operator for NULL vals
			$eq = $this->correctComparisonOperatorForNullVal($val, $eq);

			# In cases where "$eq $val" is "IS NOT NULL"
			if($this->isNegativeComparisonOperator($eq) && $val === NULL){
				return "`{$table['alias']}`.`{$col}` {$eq} NULL";
			}

			if(!in_array($eq, self::ARRAY_COMPARISON_OPERATORS) && str::isNumericArray($val)){
				// If the eq is NOT an array comparison operator, but the val is still an array
				switch(count($val)) {
				case 2:
					$counterparty_table = [
						"alias" => $val[0],
						"col" => $val[1],
					];

					# Both values have to exist
					if(!$counterparty_table['alias'] || !$counterparty_table['col']){
						// If either is missing, we can't continue
						return NULL;
					}
					break;
				case 3:
				case 4:
				case 5:
					$counterparty_table = [
						"db" => $val[0],
						"name" => $val[1],
						"col" => $val[2],
						"pre" => $val[3],
						"post" => $val[4],
					];
					break;
				}

				# Check the counterparty
				if(!$this->ensureCounterpartyCompleteness($counterparty_table)){
					return NULL;
				}

				# Collecting all tables and parent tables with children that have where clauses
				if($where){
					$this->setTableAliasWithWhere([$table['alias'], $counterparty_table['alias']]);
				}

				# When the counterparty column is JSON *and* the comparison operator is negative
				if($this->isColumnJson($counterparty_table, $counterparty_table['col'])){
					if($this->isNegativeComparisonOperator($eq)){
						return "({$table['alias']}`.`{$col}` NOT MEMBER OF (`{$counterparty_table['alias']}`.`{$counterparty_table['col']}`) OR `{$table['alias']}`.`{$col}` IS NULL)";
					}
				}

				# Create an equivalent $val string for the counterparty
				$val = "{$counterparty_table['pre']}`{$counterparty_table['alias']}`.`{$counterparty_table['col']}`{$counterparty_table['post']}";
			}

			# When val is NOT an array or when the eq is an array comparison operator
			else {
				# If the val already includes backticks or periods, keep it as is and assume the user knows what they're doing
				if($val != $this->getColFromColString($val)){
					// Do nothing and assume the user knows what they're doing
				}

				# Ensure the formatted value is valid
				else if(($val = $this->formatComparisonVal($val, true)) === NULL){
					//A legit value can be "0"
					return NULL;
				}

				if($where){
					# Collecting all tables and parent tables with children that have where clauses
					$this->setTableAliasWithWhere([$table['alias']]);
				}

			}

			# Negate missing NULLs in negative comparisons
			if($this->isNegativeComparisonOperator($eq)){
				return "(`{$table['alias']}`.`{$col}` {$eq} {$val} OR `{$table['alias']}`.`{$col}` IS NULL)";
				/**
				 * In cases where a condition is that a value is NOT (!=, <>, NOT IN) something,
				 * those values that are NULL will also be omitted. This prevents that from happening.
				 */
			}

			return "`{$table['alias']}`.`{$col}` {$eq} {$val}";

		} # ["col", "BETWEEN", "1", "5"],
		else if(is_numeric($col) && is_array($val) && (count($val) == 4) && (!is_array($val[1]) && strtoupper($val[1]) == "BETWEEN")){
			[$col, $eq, $from_val, $to_val] = $val;

			# Ensure the join table column exists
			if(!$this->columnExists($table, $col)){
				return NULL;
			}

			# Ensure the formatted FROM value is valid
			if(($from_val = $this->formatComparisonVal($from_val, true)) === NULL){
				return NULL;
			}

			# Ensure the formatted TO value is valid
			if(($to_val = $this->formatComparisonVal($to_val, true)) === NULL){
				return NULL;
			}

			if($where){
				# Collecting all tables and parent tables with children that have where clauses
				$this->setTableAliasWithWhere([$table['alias']]);
			}

			return "`{$table['alias']}`.`{$col}` BETWEEN {$from_val} AND {$to_val}";

		}

		# ["AGGREGATE_FUNCTION", "col", "eq", "val"]
		else if(is_numeric($col) && is_array($val) && (count($val) == 4) && !array_filter($val, "is_array") && $this->isAggregateFunction($val[0])){
			[$agg_function, $col, $eq, $val] = $val;

			# Ensure the join table column exists
			if(!$this->columnExists($table, $col)){
				return NULL;
			}

			# Ensure comparison operator is valid
			if(!$this->isValidComparisonOperator($eq)){
				return NULL;
			}

			# Ensure the formatted value is valid
			if(($val = $this->formatComparisonVal($val, true)) === NULL){
				//A legit value can be "0"
				return NULL;
			}

			if($where){
				# Collecting all tables and parent tables with children that have where clauses
				$this->setTableAliasWithWhere([$table['alias']]);
			}

			return "{$agg_function}(`{$table['alias']}`.`{$col}`) {$eq} {$val}";
		}

		# ["col", "=", "table_alias", "col"],
		else if(is_numeric($col) && is_array($val) && (count($val) == 4) && !array_filter($val, "is_array")){
			[$col, $eq, $tbl_alias, $tbl_col] = $val;

			# Ensure the join table column exists
			if(!$this->columnExists($table, $col)){
				return NULL;
			}

			# Ensure comparison operator is valid
			if(!$this->isValidComparisonOperator($eq)){
				return NULL;
			}

			# In cases where "$eq $val" is "IS NOT NULL"
			if($this->isNegativeComparisonOperator($eq) && $val === NULL){
				return "`{$table['alias']}`.`{$col}` {$eq} NULL";
			}

			# Negate missing NULLs in negative comparisons
			if($this->isNegativeComparisonOperator($eq)){
				# Collecting all tables and parent tables with children that have where clauses
				$this->setTableAliasWithWhere([$table['alias']]);

				return "(`{$table['alias']}`.`{$col}` {$eq} `{$tbl_alias}`.`{$tbl_col}` OR `{$table['alias']}`.`{$col}` IS NULL)";
				/**
				 * In cases where a condition is that a value is NOT (!=, <>, NOT IN) something,
				 * those values that are NULL will also be omitted. This prevents that from happening.
				 */
			}

			# Ensure table alias exists
			if(!$tbl = $this->tableAliasExists($tbl_alias)){
				return NULL;
			}

			# Get an update (at times parent_aliases are prefixed)
			$tbl_alias = $tbl['alias'];

			if($where){
				# Collecting all tables and parent tables with children that have where clauses
				$this->setTableAliasWithWhere([$table['alias'], $tbl_alias]);
			}

			return "`{$table['alias']}`.`{$col}` {$eq} `{$tbl_alias}`.`{$tbl_col}`";

		} # "col" => "val",
		else {
			# Ensure the join table column exists
			if(!$this->columnExists($table, $col)){
				return NULL;
			}

			# Ensure correct comparison operator for NULL vals
			$eq = $this->correctComparisonOperatorForNullVal($val, "=");

			# Ensure the formatted value is valid
			if(($val = $this->formatComparisonVal($val, true)) === NULL){
				//A legit value can be "0"
				return NULL;
			}

			if($where){
				# Collecting all tables and parent tables with children that have where clauses
				$this->setTableAliasWithWhere([$table['alias']]);
			}

			return "`{$table['alias']}`.`{$col}` {$eq} {$val}";
		}
	}

	/**
	 * A JSON WHERE clause is a bit different from a regular WHERE clause.
	 * It caters for JSON columns and JSON functions.
	 *
	 * The following formats are all accepted:
	 * <code>
	 * "col" => ["JSON_EXTRACT", "key", "eq", "val"]
	 *
	 * "col" => ["JSON_CONTAINS", "val"]
	 * "col" => ["JSON_CONTAINS", "val", "path"]
	 * "col" => ["JSON_CONTAINS", "val", "path", "NOT"]
	 *
	 * "col" => ["JSON_OVERLAPS", "val"]
	 * "col" => ["JSON_OVERLAPS", ["val"]]
	 * "col" => ["JSON_OVERLAPS", "val", "NOT"]
	 * "col" => ["JSON_OVERLAPS", ["val"], "NOT"]
	 * </code>
	 *
	 *
	 * @param array $table
	 * @param mixed $col
	 * @param mixed $val
	 *
	 * @return string|null
	 */
	private function getJsonWhere(array $table, $col, $val): ?string
	{
		# col must be the name of a column
		if(!is_string($col)){
			return NULL;
		}

		# col must be the name of a JSON column
		if(!$this->isColumnJson($table, $col)){
			//if $col is NOT a JSON column
			return NULL;
		}

		# val must be an array
		if(!is_array($val)){
			return NULL;
		}

		# The first element of val must be a JSON function
		$json_function = array_shift($val);
		if(!$this->isJsonFunction($json_function)){
			// If the first element of val is NOT a JSON function
			return NULL;
		}

		switch($json_function) {
		case "JSON_EXTRACT":
			# The second element of the val is the key string
			$key = array_shift($val);

			# The third element is the comparison operator
			$eq = array_shift($val);

			# Ensure it's a valid comparison operator
			if(!$this->isValidComparisonOperator($eq)){
				return NULL;
			}

			# The fourth element is what is being compared against
			$comparison = array_shift($val);

			# Format the val and ensure it's a valid value
			if(($comparison = $this->formatComparisonVal($comparison, true)) === NULL){
				return NULL;
			}

			return "{$json_function}(`{$table['alias']}`.`{$col}`, '\$.\"{$key}\"') {$eq} {$comparison}";

		case "JSON_CONTAINS":
			# The second element is what is being compared against
			$comparison = array_shift($val);

			# Format the val and ensure it's a valid value
			if(($comparison = $this->formatComparisonVal($comparison, true)) === NULL){
				return NULL;
			}

			# Wrap the comparison in JSON_QUOTE
			$comparison = "JSON_QUOTE({$comparison})";
			// Not 100% sure if this is necessary

			# The optional third element is the path
			if($val){
				$path = array_shift($val);
				$where = "{$json_function}(`{$table['alias']}`.`{$col}`, {$comparison}, '\$.\"{$path}\"')";
			}
			else {
				$where = "{$json_function}(`{$table['alias']}`.`{$col}`, {$comparison})";
			}

			# If the (optional) fourth element is set, assume it's a negation
			if($val){
				return "({$where} = 0 OR `{$table['alias']}`.`{$col}` IS NULL)";
			}

			return "{$where} = 1";

		case "JSON_OVERLAPS":
			# The second element is what is being compared against
			$comparison = array_shift($val);

			# Ensure it's an array
			$comparison = is_array($comparison) ? $comparison : [$comparison];

			# JSON encode it
			$comparison = "'" . str::i(json_encode($comparison)) . "'";

			$where = "{$json_function}(`{$table['alias']}`.`{$col}`, {$comparison})";

			# If the optional third element is set, assume it's a negation
			if($val){
				return "{$where} = 0";
			}

			return "{$where} = 1";

		case "JSON":
		case "JSON_ARRAY_APPEND":
		default:
			throw new \Exception("The {$json_function} function is not yet supported in a WHERE clause.");
		}
	}

	/**
	 * Retrieves col from the following patterns:
	 * - `table`.`col`
	 * - `db::table`.`col`
	 *
	 * @param string|null $col
	 *
	 * @return string|array|null
	 */
	private function getColFromColString($col)
	{
		# If by mistake, an array is passed
		if(is_array($col)){
			return $col;
		}

		# If the column name uses backticks and is using pairs of backticks
		if(strpos($col, "`") !== false && substr_count($col, "`") % 2 == 0){
			# Separate the different elements each wrapped in `
			$col_array = array_filter(explode("`", $col));
			# We're only interested in the last element, which should be the column name
			return array_pop($col_array);
		}

		# Otherwise, just return col as is
		return $col;
	}

	/**
	 * Checks a counterparty table and column to ensure
	 * they all exist. A counterparty is the table being
	 * compared against in either a WHERE or an ON clause.
	 *
	 * Will throw an error if the given
	 * alias does not exist.
	 *
	 * @param array $counterparty_table
	 *
	 * @return bool
	 * @throws BadRequest
	 */
	private function ensureCounterpartyCompleteness(array &$counterparty_table): bool
	{
		# Ensure we have an alias
		if(!$counterparty_table['alias']){
			// If we don't have an alias
			if($counterparty_table['name']){
				// But we have a name

				# Get the alias from the name (and db if provided)
				$counterparty_table['alias'] = $this->getDbAndTableString($counterparty_table['db'], $counterparty_table['name']);
			}
		}

		# Ensure counterparty table alias exists (and get an update if there is one)
		if($counterparty_update = $this->tableAliasExists($counterparty_table['alias'])){
			# Get an update (don't update the whole array, because it also contains the col, pre, and post keys)

			$counterparty_table['name'] = $counterparty_update['name'];
			// If only an alias was given, get the name

			$counterparty_table['alias'] = $counterparty_update['alias'];
			// At times parent_aliases are prefixed
		}

		else {
			throw new mysqli_sql_exception("Counterparty table alias <code>{$counterparty_table['alias']}</code> cannot be found.");
		}

		# Ensure the counterparty table exists
		if(!$this->columnExists($counterparty_table, $counterparty_table['col'])){
			return false;
		}

		# Both values have to exist
		if(!$counterparty_table['alias'] || !$counterparty_table['col']){
			// If either is missing, we can't continue
			return false;
		}

		return true;
	}

	private function getCounterpartyValString(array $table, string $col, array $counterparty_table, ?bool $where): ?string
	{
		# Ensure the join table column exists
		if(!$this->columnExists($table, $col)){
			return NULL;
		}

		# Check the counterparty
		if(!$this->ensureCounterpartyCompleteness($counterparty_table)){
			return NULL;
		}

		if($counterparty_table['pre'] && !$counterparty_table['post']){
			# If pre has been set but post hasn't assume post is just an end parenthesis
			$counterparty_table['post'] = ")";
		}

		if($counterparty_table['post'] && !$counterparty_table['pre']){
			# If post has been set but pre hasn't, remove the post
			$counterparty_table['post'] = NULL;
		}

		# Collecting all tables and parent tables with children that have where clauses
		if($where){
			$this->setTableAliasWithWhere([$table['alias'], $counterparty_table['alias']]);
		}

		# Counterparty column is JSON
		if($this->isColumnJson($counterparty_table, $counterparty_table['col'])){
			// Pre and post are ignored if the column is JSON
			return "`{$table['alias']}`.`{$col}` MEMBER OF (`{$counterparty_table['alias']}`.`{$counterparty_table['col']}`)";
		}

		# Counterparty column is NOT JSON (most common)
		return "`{$table['alias']}`.`{$col}` = {$counterparty_table['pre']}`{$counterparty_table['alias']}`.`{$counterparty_table['col']}`{$counterparty_table['post']}";

		/**
		 * In cases where the same table from the same database
		 * is referenced, and tbl_db + tbl_name are given,
		 * the assumption is that it's the first table that is
		 * referenced here.
		 */
	}

	/**
	 * NULL vals will only work with IS and IS NOT comparison operators.
	 * This fixes any errors the user may have made by using = or <> or !=.
	 *
	 * @param $val
	 * @param $eq
	 *
	 * @return string
	 */
	protected function correctComparisonOperatorForNullVal($val, string $eq): string
	{
		# If the val is NOT NULL, ignore and return the operator as is
		if($val !== NULL){
			return $eq;
		}

		# If the operator is negative, return a negative NULL operator
		if($this->isNegativeComparisonOperator($eq)){
			return "IS NOT";
		}

		# Most commonly, return "IS" (instead of =)
		return "IS";
	}

	/**
	 * Create the row limit string, based on either start+length or length/limit values.
	 * If neither of the three values are given, the string value is not set.
	 *
	 * @param array|int|null $limit
	 * @param int|null       $start
	 * @param int|null       $length
	 * @param int|null       $offset
	 */
	protected function setLimit($limit, ?int $start = NULL, ?int $length = NULL, ?int $offset = NULL): void
	{
		if(is_array($limit)){
			[$start, $length] = $limit;
		}

		if($start && $length){
			$this->limit = "LIMIT {$start}, {$length}";
		}

		else if($length){
			$this->limit = "LIMIT {$length}";
		}

		else if($limit){
			$this->limit = "LIMIT {$limit}";
		}

		else if($offset){
			$this->limit = "LIMIT {$offset}, 18446744073709551615";
		}
	}

	protected function getJoinsSQL(?bool $with_where = true, ?bool $without_where = true): ?string
	{
		if(!$this->join){
			return NULL;
		}

		$tables = [];

		$table_alias_with_where = $this->getTableAliasWithWhereAndOrder();

		foreach($this->join as $type => $joins){
			foreach($joins as $join){
				# Handle joins that are sub-queries
				if($join['sub_query']){
					$tables[] = $this->getSubQueryJoinSQL($type, $join);
					$tables[] = $this->getConditionsSQL("ON", $join['on'], $table_alias_with_where, NULL);
					continue;
				}

				# If we ONLY want those tables that HAVE a where/order clause
				if($with_where && !$without_where){
					if(!$table_alias_with_where[$join['table']['alias']]){
						continue;
					}

					$tables[] = $this->getJoinTableSQL($type, $join['table']);
					$tables[] = $this->getConditionsSQL("ON", $join['on'], $table_alias_with_where, NULL);
					continue;
				}

				# If we ONLY want those tables that DON'T have a where/order clause
				if(!$with_where && $without_where){
					if($table_alias_with_where[$join['table']['alias']]){
						continue;
					}

					$tables[] = $this->getJoinTableSQL($type, $join['table']);
					$tables[] = $this->getConditionsSQL("ON", $join['on'], NULL, $table_alias_with_where);
					continue;
				}


				$tables[] = $this->getJoinTableSQL($type, $join['table']);
				$tables[] = $this->getConditionsSQL("ON", $join['on']);
			}
		}

		return implode("\r\n", array_filter($tables));
	}

	protected function getLimitSQL(): ?string
	{
		return $this->limit;
	}

	protected function getWhereSQL(?array $alias_only = NULL, ?array $except_alias = NULL): ?string
	{
		return $this->getConditionsSQL("WHERE", $this->getAllWhereConditions($alias_only, $except_alias));
	}

	/**
	 * Returns all where conditions from all tables
	 * as strings in a simple array with "AND" and "OR" root keys.
	 *
	 * @param string|null $alias_only
	 * @param string|null $except_alias
	 *
	 * @return array
	 */
	protected function getAllWhereConditions(?array $alias_only = NULL, ?array $except_alias = NULL): array
	{
		$wheres = [];
		$where = [];

		# From the main table
		if(is_array($this->where)){
			foreach($this->where as $type => $conditions){
				foreach($conditions as $condition){
					$wheres[$this->table['alias']][$type][] = $condition;
				}
			}
		}

		# From any joins
		if(is_array($this->join)){
			foreach($this->join as $join_type => $joins){
				foreach($joins as $join){
					if($join['where']){
						foreach($join['where'] as $type => $conditions){
							foreach($conditions as $condition){
								$wheres[$join['table']['alias']][$type][] = $condition;
							}
						}
					}
				}
			}
		}

		# Optional filter on table alias
		foreach($wheres as $alias => $types){
			if($alias_only){
				if(!in_array($alias, $alias_only)){
					continue;
				}
			}
			if($except_alias){
				if(in_array($alias, $except_alias)){
					continue;
				}
			}
			foreach($types as $type => $conditions){
				$where[$type] = array_merge($where[$type] ?: [], $conditions ?: []);
			}
		}

		return $where;
	}

	/**
	 * Generates and returns a given join's conditions.
	 *
	 * @param string     $condition_type
	 * @param array|null $on
	 * @param array|null $only_aliases
	 * @param array|null $exclude_aliases
	 *
	 * @return string|null
	 */
	protected function getConditionsSQL(string $condition_type, ?array $on, ?array $only_aliases = NULL, ?array $exclude_aliases = NULL): ?string
	{
		if(!is_array($on)){
			return NULL;
		}

		$strings = [];

		foreach($on as $type => $conditions){
			$type = strtoupper($type);

			# Trim the conditions
			$conditions = array_unique(array_filter($conditions));

			/**
			 * This is a little hacky, but basically, as join (and where)
			 * conditions are written out in string format in full before we know
			 * what tables go in the sub-query (if there is a limit + join) and
			 * which do not, the joins (and where) are written for a non-sub-query
			 * query, meaning `alias`.`column`.
			 *
			 * In situations where we DO have a sub-query, and the column to join is
			 * IN the sub-query, the only reference to it in the wider query is via
			 * its alias `alias.column`. Thus, for those situations, we need to pull out
			 * the `.` and replace it with a simple .
			 */
			if($exclude_aliases){
				foreach($conditions as $id => $condition){
					foreach($exclude_aliases as $alias){
						if(strpos($condition, "`{$alias}`.`") && $alias != $this->table['alias']){
							//the main table retains the `alias`.`column` format, so we don't need to do the replacement there
							$conditions[$id] = str_replace("`{$alias}`.`", "`{$alias}.", $condition);
						}
					}
				}
			}

			$prefix = $strings ? "AND " : NULL;

			if($type == "OR"){
				$strings[] = $prefix . "(\r\n\t" . implode("\r\n\t{$type} ", $conditions) . "\r\n)";
			}
			else {
				$strings[] = $prefix . implode("\r\n{$type} ", $conditions);
			}

		}

		if(!array_filter($strings)){
			return NULL;
		}

		$condition_type = strtoupper($condition_type);

		return "{$condition_type} " . implode("\r\n", $strings);
	}

	/**
	 * Returns a formatted string to prefix a join.
	 *
	 * @param string $type
	 * @param array  $table
	 *
	 * @return string
	 */
	protected function getJoinTableSQL(string $type, array $table): string
	{
		$type = $this->getJoinType($type);

		if($table['is_tmp']){
			return "{$type} `{$table['name']}` AS `{$table['alias']}`";
		}

		if($this->ctes[$table['name']]){
			return "{$type} `{$table['name']}` AS `{$table['alias']}`";
		}

		return "{$type} `{$table['db']}`.`{$table['name']}` AS `{$table['alias']}`";
	}

	/**
	 * Because of the unusual way STRAIGHT_JOIN joins are written,
	 * we've had to make this method to cater for it.
	 *
	 * @param string $type
	 *
	 * @return string
	 */
	protected function getJoinType(string $type): string
	{
		switch($type) {
		case "STRAIGHT":
			return "STRAIGHT_JOIN";
		default:
			return "{$type} JOIN";
		}
	}

	protected function getSubQueryJoinSQL(string $type, array $join): string
	{
		# Append a tab before every line
		$join['sub_query'] = str_replace("\n", "\n\t", $join['sub_query']);
		$type = $this->getJoinType($type);
		return "{$type} (\n{$join['sub_query']}\n) AS `{$join['table']['alias']}`";
	}

	/**
	 * Set the columns that are going to go to the SET section of the INSERT or UPDATE query.
	 *
	 * @param array|null        $set
	 * @param array|string|null $html
	 * @param bool|null         $ignore_empty If set to TRUE, will not throw an exception if no columns are to be set
	 * @param bool|null         $include_meta If set to FALSE, will allow insert/update of *any* column
	 */
	protected function setSet(?array $set, $html = NULL, ?bool $ignore_empty = NULL, ?bool $include_meta = NULL): void
	{
		if(!$set){
			if($ignore_empty){
				return;
			}
			throw new mysqli_sql_exception("No data was given to set in the <code>{$this->table['name']}</code> table.");
		}
		if(!str::isNumericArray($set)){
			//if only one column is being inserted
			$set = [$set];
		}

		# Add the row(s) to the global variable
		$this->set = $set;

		# Add the columns that may contain HTML to the global variable
		$html = is_string($html) ? [$html] : $html;
		$this->html = $html;

		# Grab all the columns from all the rows (not all rows need to have the same number of columns)
		foreach($this->set as $row){
			# From each row, grab all the columns
			$this->addColumns(array_keys($row));
		}

		# Remove columns the user cannot set
		if($include_meta !== false){
			//But only if include meta hasn't explicitly been set to false
			$this->removeIllegalColumns();
		}
	}

	/**
	 * Make sure that the *USER* does not try to insert values
	 * into fields they're not allowed to insert values into,
	 * or don't exist.
	 *
	 * The normal path reads from cached table metadata. If the caller is trying to write a
	 * column that the cache does not know about yet, we do one targeted refresh before
	 * filtering the requested columns. That lets long-lived sessions survive deploy-time
	 * schema changes without forcing every write path to refresh metadata up front.
	 */
	protected function removeIllegalColumns(): void
	{
		# If this table has no columns the user can set
		if(!$table_metadata = $this->getTableMetadata($this->table)){
			throw new mysqli_sql_exception("The <code>{$this->table['name']}</code> table has no columns that can be set.");
		}

		# Take into consideration that columns in mySQL are case-insensitive, but array keys in PHP are case-sensitive
		$table_metadata = array_change_key_case($table_metadata, CASE_LOWER);
		$this->columns = array_map("strtolower", $this->columns);

		# If the cache predates a schema change, refresh once and re-check the requested columns
		if(array_diff($this->columns, array_keys($table_metadata))){
			// A missing requested column is the clearest signal that the session cache is stale.
			$table_metadata = array_change_key_case($this->getTableMetadata($this->table, true), CASE_LOWER);
		}

		# Only keep the columns that actually exist in the table (and that the user can update/insert)
		$this->columns = array_intersect($this->columns, array_keys($table_metadata));
	}

	/**
	 * Add a column to the list of columns that will be populated by the insert.
	 *
	 * @param $columns
	 */
	protected function addColumns(?array $columns)
	{
		$this->columns = array_unique(array_merge($this->columns ?: [], $columns ?: []));
	}

	/**
	 * Formats a value that is to be inserted with INSERT/UPDATE.
	 * The format is contextually dependant, thus table and column
	 * info are required.
	 *
	 * @param array  $table
	 * @param string $col
	 * @param        $val
	 *
	 * @return string|null
	 */
	protected function formatInsertVal(array $table, string $col, $val): ?string
	{
		# Table column meta data
		$table_metadata = $this->getTableMetadata($table);

		# Ensure JSON columns always have array values (unless the string is already JSON)
		if($table_metadata[$col]['DATA_TYPE'] == "json" && !is_array($val) && strlen($val) && !str::isJson($val)){
			$val = [$val];
		}

		# Array values are not allowed, with exceptions
		if(is_array($val)){

			# Empty arrays
			if(empty($val)){
				//if it's an empty array
				return "NULL";
			}

			# JSON columns
			if($table_metadata[$col]['DATA_TYPE'] == "json"){
				$json = json_encode($val);
				$json = str_replace("\\", "\\\\", $json);
				$json = str_replace("'", "\'", $json);
				return "'{$json}'";
				//The array will be converted to a JSON string, backslashes and  single quotes escaped and the whole string wrapped in single quotes
			}

			# Non-empty array with a single empty key and empty sub value
			while(true) {
				foreach($val as $k => $v){
					if(is_array($k) || is_array($v)){
						break 2;
					}
					if(trim($k) || trim($v)){
						break 2;
					}
				}
				return "NULL";
			}

			$json = json_encode($val);
			$json = str_replace("\\", "\\\\", $json);
			$json = str_replace("'", "\'", $json);
			return "'{$json}'";
			// Testing how much more useful it would be to convert any value to JSON instead of giving an error

			# Otherwise, arrays are not allowed and will return an error
			throw new mysqli_sql_exception("Set values cannot be in array form. The following array was attempted set for the <b>{$col}</b> column: <pre>" . print_r($val, true) . "</pre>");
		}

		# Blobs (any data sent to blob columns must remain untouched)
		if($table_metadata[$col]['DATA_TYPE'] == "blob"){
			$html = true;
		}

		# HTML columns
		if(in_array($col, $this->html ?: [])){
			/**
			 * Only if a column is explicitly marked as
			 * can contain HTML can it contain HTML.
			 */
			$html = true;
		}

		# Timestamps
		if($table_metadata[$col]['DATA_TYPE'] == 'timestamp'){
			/**
			 * If the field is set to TIMESTAMP (and not DATETIME),
			 * the assumption is that the field is expecting UNIX timestamps.
			 * However, mySQL doesn't seem to accept actual timestamp INTs
			 * as input.
			 * Thus the input must be translated to a more
			 * traditional datetime string. This ignores timezones.
			 */
			if(is_numeric($val)){
				$dt = date_create('@' . $val);
				$dt->setTimeZone(new \DateTimeZone(date_default_timezone_get()));
				$val = $dt->format("Y-m-d H:i:s");
			}
		}

		# Date
		if($table_metadata[$col]['DATA_TYPE'] == 'date'){
			# To ensure that dates in other formats are understood
			if(is_string($val) && strtotime($val)){
				$dt = date_create('@' . strtotime($val));
				$dt->setTimeZone(new \DateTimeZone(date_default_timezone_get()));
				$val = $dt->format("Y-m-d");
			}

			if(!$val && is_string($val)){
				//if the value is ""
				return "NULL";
				// Because datetime columns do not accept strings, even empty ones
			}
		}

		# Datetime
		if($table_metadata[$col]['DATA_TYPE'] == 'datetime'){
			# To ensure that date-times in other formats are understood
			if(is_string($val) && strtotime($val)){
				$dt = date_create('@' . strtotime($val));
				$dt->setTimeZone(new \DateTimeZone(date_default_timezone_get()));
				$val = $dt->format("Y-m-d H:i:s");
			}

			if(!$val && is_string($val)){
				//if the value is ""
				return "NULL";
				// Because datetime columns do not accept strings, even empty ones
			}
		}

		# Int columns
		if($table_metadata[$col]['DATA_TYPE'] == 'int'){
			if(!strlen($val) || !is_numeric($val)){
				//if the value is ""
				return "NULL";
				// Because INT columns do not accept strings, even empty ones
			}
		}

		# Tinyint columns
		if($table_metadata[$col]['DATA_TYPE'] == 'tinyint'){
			/**
			 * The assumption here is that if the data type is tinyint,
			 * it's used as a de facto boolean data type.
			 * Thus, string true/false values are translated to 1/NULL values.
			 */
			if($val == "true"){
				return (int)1;
			}
			if($val == "false"){
				return "NULL";
			}
			if(!$val){
				//"", "0", 0
				return "NULL";
			}
		}

		# Format the value, ensure it conforms
		$val = $this->formatComparisonVal($val, $html);
		if($val === NULL){
			//A legit value can be "0"

			return "NULL";
			//if the value is not accepted, set it to be NULL
		}

		//		echo "{$col}: {$table_metadata[$col]['DATA_TYPE']}: {$val}\r\n";

		return $val;
	}

	/**
	 * Formats values used in comparisons, either in WHERE or ON clauses.
	 * Is also used at the tail end of the SET formatting for INSERT and UPDATE.
	 *
	 * @param mixed|null $val
	 *
	 * @return mixed
	 */
	protected function formatComparisonVal($val, ?bool $html = NULL)
	{
		if(str::isNumericArray($val)){
			//if the vals are an an array (belonging to the IN/NOT IN function)
			foreach($val as $v){
				if(($v = $this->formatComparisonVal($v, true)) === NULL){
					//A legit value can be "0" or HTML
					continue;
				}
				$vals[] = $v;
			}
			return "(" . implode(",", array_unique($vals)) . ")";
		}

		if(is_array($val)){
			if(empty($val)){
				//If an empty array has been passed, return NULL
				return NULL;
			}
			throw new BadRequest("The following associative array was sent as part of a value comparison. Only numeric arrays are accepted. " . str::var_export($val, true));
		}

		if($val === NULL){
			//If the val is actual NULL, switch it to the mySQL string equivalent
			return "NULL";
		}

		if($val === true){
			//if the value is boolean TRUE, replace it with a 1
			return 1;
		}

		if($val === false){
			//if the value is a boolean FALSE, ignore it completely
			return NULL;
		}

		if(!strlen($val)){
			//If the value has no length (contains no characters)
			return "NULL";
			//This could be problematic, because it means that no field can contain the '' (empty string) value.
		}
		/**
		 * if someone searches for col = '' it return col = NULL, which isn't the same.
		 * If it's commented out, it may cause problems
		 * elsewhere when someone searches for col = '' but wanted the default to
		 * be that we ignore this comparison all together.
		 */

		if($val == "NOW()"){
			//If it's a datetime function
			return $val;
		}

		if($val == "CURDATE()"){
			//If it's a date function
			return $val;
		}

		if(is_int($val) || is_float($val)){
			//if it's a number or a float, return it as is
			return $val;
		}

		# Tidy up the value (after we've checked it's not boolean or NULL)
		$val = str::i($val, $html);

		# Enclose with single quotes
		return "'{$val}'";
	}

	const COMPARISON_OPERATORS = [
		"=",
		"!=",
		"<",
		">",
		"<=",
		">=",
		"<>",
		"<=>",
		"IS",
		"IS NOT",
		"LIKE",
		"NOT LIKE",
		"IN",
		"NOT IN",
	];

	const NEGATIVE_COMPARISON_OPERATORS = [
		"!=",
		"<>",
		"IS NOT",
		"NOT LIKE",
		"NOT IN",
	];

	const ARRAY_COMPARISON_OPERATORS = [
		"IN",
		"NOT IN",
	];

	/**
	 * Checks to see if the operator is a valid mySQL comparison operator.
	 *
	 * @param string $operator
	 *
	 * @return bool
	 */
	protected function isValidComparisonOperator(string $operator): bool
	{
		return in_array(strtoupper($operator), self::COMPARISON_OPERATORS);
	}

	/**
	 * Checks to see if the operator is a negative one.
	 *
	 * @param string $operator
	 *
	 * @return bool
	 */
	protected function isNegativeComparisonOperator(string $operator): bool
	{
		return in_array(strtoupper($operator), self::NEGATIVE_COMPARISON_OPERATORS);
	}

	/**
	 * Returns column metadata for a table in `column_name => information_schema_row` form.
	 *
	 * This is the public entry point used throughout the SQL layer. It normalises the caller's
	 * table reference, routes temp tables to the thread-scoped cache path, routes real tables to
	 * the session-persisted schema cache, and optionally filters out columns that callers are not
	 * allowed to write to.
	 *
	 * Can be called externally like so:
	 * <code>
	 * $this->sql->getTableMetadata($tbl, true, true);
	 * </code>
	 *
	 * @param string|array $table   A table array (containing at least `db` and `name` keys), or a
	 *                              bare table name in the default database.
	 * @param bool|null    $refresh If TRUE, invalidate the relevant cache branch before reloading.
	 * @param bool|null    $all     If TRUE, return all columns instead of only user-writeable ones.
	 *
	 * @return array Column metadata keyed by column name.
	 * @throws BadRequest
	 * @throws \Swoole\ExitException
	 */
	public function getTableMetadata($table, ?bool $refresh = NULL, ?bool $all = NULL): array
	{
		# The table variable can either be an array
		if(is_array($table)){
			# Table _name_ must be present
			if(!$table['name']){
				throw new \Exception("Table name missing from the table array: " . str::var_export($table, true));
			}

			if($table['is_tmp']){
				//tmp tables don't have DBs

				# So we give them the faux db name "tmp" for reference
				$table['db'] = "tmp";
			}

			else {
				# If no table DB has been provided, use the default one
				$table['db'] = $table['db'] ?: $_ENV['db_database'];
			}
		}

		# Or it can be a string
		if(is_string($table)){
			$table = [
				"name" => $table,
				"db" => $_ENV['db_database'],
			];
		}
		// If it's a string, we're assuming it's NOT a tmp table

		# If we're dealing with a temp table, load the table only
		if($table['is_tmp']){
			$this->loadTmpTableMetadata($table['name'], $refresh);
		}

		# Otherwise, load the whole database
		else {
			$this->loadDatabaseMetadata($table['db'], $table['name'], $refresh);

			# Ensure newly created tables are captured
			if(!$this->meta[$table['db']][$table['name']]){
				// A cache miss here often means the table was created earlier in the same request.
				# Rerun the loading, just in case
				$this->loadDatabaseMetadata($table['db'], $table['name'], true);
			}
		}

		# If all columns are to be extracted
		if($all){
			return $this->meta[$table['db']][$table['name']] ?: [];
		}

		# If only those that the user can update, filter the table columns
		$columns_user_cannot_update = $this->getTableColumnsUsersCannotUpdate($table['name']);
		return array_filter($this->meta[$table['db']][$table['name']] ?: [], function($col) use ($columns_user_cannot_update){
			# We only want those that are NOT on the list of columns the user cannot update
			return !in_array($col, $columns_user_cannot_update);
		}, ARRAY_FILTER_USE_KEY);
		// We're using the ARRAY_FILTER_USE_KEY flag because the column name is in the key
	}

	/**
	 * Load database metadata.
	 *
	 * To dramatically reduce calls to the DB to check if a database,
	 * table or column exists, we load all the metadata for an entire
	 * database with a single call.
	 *
	 * This method hydrates from the session cache first, only touches the database on a cache
	 * miss, and then writes the fresh schema snapshot back to the session. The cache is keyed
	 * by real database/table names so it survives across AJAX requests in the same PHP session.
	 *
	 * @param string      $db
	 * @param string|null $table   Optional table name whose branch should be present in cache.
	 * @param bool|null   $refresh If TRUE, invalidate the relevant cache branch before loading.
	 * @param bool|null   $retrying Retained for signature compatibility with older call sites.
	 *
	 * @throws \Swoole\ExitException|BadRequest
	 */
	private function loadDatabaseMetadata(string $db, ?string $table = NULL, ?bool $refresh = NULL, ?bool $retrying = NULL): void
	{
		# Reuse any persisted cache before touching the database
		$this->hydratePersistentSchemaCache($db, $table);

		# Clear any cache if the loaded data is to be refreshed
		if($refresh){
			$this->invalidatePersistentSchemaCache($db, $table);
		}

		# We're only doing this when the requested schema is not already cached
		if($table){
			// Table-level cache hits are enough for the callers that only need one table verified.
			if(!empty($this->meta[$db][$table])){
				return;
			}
		}
		else if(!empty($this->meta[$db])){
			return;
		}

		# Only validate the connection if we actually need to hit INFORMATION_SCHEMA
		$this->ensureMetadataConnection($db);

		$table_filter = $table ? "AND `TABLE_NAME` = '{$table}'" : "";

		# Write the query for database metadata
		$query = "
		SELECT
		       `TABLE_SCHEMA`,
		       `TABLE_NAME`,
		       `COLUMN_NAME`,
		       `ORDINAL_POSITION`,
		       `DATA_TYPE`,
		       `NUMERIC_PRECISION`,
		       `NUMERIC_SCALE`,
		       `CHARACTER_MAXIMUM_LENGTH`
		FROM `INFORMATION_SCHEMA`.`COLUMNS`
		WHERE `TABLE_SCHEMA` = '{$db}'
		{$table_filter}
		ORDER BY `TABLE_SCHEMA`, `TABLE_NAME`, `ORDINAL_POSITION`";
		// The columns are used by a variety of scripts, primarily the Grow() class.

		$sql = new Run($this->mysqli);
		$result = $sql->run($query);

		# Go through the result (assuming the database exists)
		if(is_array($result['rows'])){
			if($table){
				# Replace the cached snapshot for this table with the freshly loaded one
				// Clearing the old branch prevents removed columns from lingering in the cache.
				unset($this->meta[$db][$table]);
			}
			else {
				# Replace the cached snapshot for this database with the freshly loaded one
				// Clearing the old branch prevents removed tables/columns from lingering in the cache.
				unset($this->meta[$db]);
			}

			# Save each result row
			foreach($result['rows'] as $row){
				# The meta array contains DB > Table > Column data
				$this->meta[$row['TABLE_SCHEMA']][$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
			}
		}

		else {
			$query = "SHOW DATABASES LIKE '{$db}';";
			$result = $this->mysqli->query($query);
			if(!$result->num_rows){
				throw new MySqlException("Cannot find the <code>{$db}</code> database: " . var_export($result, true));
			}
		}

		# Persist the durable schema cache across requests
		$this->persistPersistentSchemaCache();
	}

	/**
	 * The tmp table equivalent of the loadDatabaseMetadata
	 * method.
	 *
	 * Because tmp tables don't have a database as such,
	 * we have to load their metadata one by one. Unlike real-table metadata, this cache stays
	 * tied to the current MySQL thread id because temp tables disappear outside that connection.
	 *
	 * @param string    $table    The tmp table name.
	 * @param bool|null $refresh  If TRUE, invalidate the cached temp-table metadata first.
	 * @param bool|null $retrying Internal recursion guard used after reconnecting.
	 *
	 * @throws \Swoole\ExitException
	 */
	protected function loadTmpTableMetadata(string $table, ?bool $refresh = NULL, ?bool $retrying = NULL): void
	{
		// Real-table metadata may already be in memory, so reload both cache layers in a fixed order.
		$this->hydratePersistentSchemaCache();
		$this->hydrateTmpSchemaCache();

		# Clear any cache if the loaded data is to be refreshed
		if($refresh){
			$this->invalidateTmpSchemaCache($table);
		}

		# We're only doing this once per DB call
		if(!empty($this->meta["tmp"][$table])){
			return;
		}

		# Write the query for table metadata
		$query = "SHOW COLUMNS FROM `{$table}`";

		# Run the query to get table metadata (assuming the database-table combo exists)
		try {
			$result = $this->mysqli->query($query);
		}

			# Retry the query, just in case the connection died
		catch(\mysqli_sql_exception $e) {
			if($retrying){
				throw new \Exception("SQL reconnection error when trying to get the metadata of a temp table [{$e->getCode()}]: {$e->getMessage()}");
			}
			$this->replaceConnection(mySQL::getNewConnection());
			// Temp tables are connection-bound, so reloading after reconnect is the only safe recovery path.
			$this->loadTmpTableMetadata($table, $refresh, true);
			return;
		}

		# Go through the result (assuming the database-table exists)
		if(is_object($result)){
			# Convert and save each result row
			// SHOW COLUMNS does not return ordinal position in INFORMATION_SCHEMA shape, so we reconstruct it.
			$ordinal_position = 0;
			while($c = $result->fetch_assoc()) {
				$ordinal_position++;
				$c = $this->convertShowColumnsRowToInformationSchemaFormat($table, $c, $ordinal_position);
				$this->meta["tmp"][$c['TABLE_NAME']][$c['COLUMN_NAME']] = $c;
			}
			$result->close();
			//Frees the memory associated with the result.
		}

		# Persist temp-table metadata only for the current connection
		$this->persistTmpSchemaCache();
	}

	/**
	 * If we get metadata from a temporary table, we have to use a different method, that requires
	 * conversion to the traditional INFORMATION_SCHEMA COLUMNS format.
	 *
	 * @param array $c
	 * @param int   $ordinal_position
	 *
	 * @return array
	 */
	private function convertShowColumnsRowToInformationSchemaFormat(string $name, array $c, int $ordinal_position): array
	{
		$numeric = [
			"tinyint" => [
				"NUMERIC_PRECISION" => 3,
				"NUMERIC_SCALE" => 0,
			],
			"int" => [
				"NUMERIC_PRECISION" => 10,
				"NUMERIC_SCALE" => 0,
			],
			"bigint" => [
				"NUMERIC_PRECISION" => 19,
				"NUMERIC_SCALE" => 0,
			],
			"float" => [
				"NUMERIC_PRECISION" => 12,
				"NUMERIC_SCALE" => NULL,
			],
		];

		$pattern = "/^([a-z]+)(?:\(([\d]+),?([\d]+)?\)(.*))?$/";
		preg_match($pattern, $c['Type'], $type);

		return [
			"TABLE_NAME" => $name,
			"COLUMN_NAME" => $c['Field'],
			"ORDINAL_POSITION" => $ordinal_position,
			"COLUMN_DEFAULT" => $c['Default'],
			"IS_NULLABLE" => $c['Null'],
			"DATA_TYPE" => $type[1],
			"CHARACTER_MAXIMUM_LENGTH" => $type[2],
			"NUMERIC_PRECISION" => $type[2] ?: $numeric[$type[1]]['NUMERIC_PRECISION'],
			"NUMERIC_SCALE" => $type[3] ?: $numeric[$type[1]]['NUMERIC_SCALE'],
			"COLUMN_TYPE" => $c['Type'],
			"EXTRA" => $c['Extra'],
		];
	}

	/**
	 * Generates and returns an order by string, if required.
	 * Checks to see if the column exists, and that the direction is valid.
	 *
	 * @param array      $table
	 * @param array|null $columns
	 * @param array|null $order_bys
	 *
	 * @return array|null
	 */
	protected function getOrderBy(array $table, ?array $columns, ?array $order_bys): ?array
	{
		if(!$order_bys){
			return NULL;
		}

		foreach($order_bys as $col => $dir){
			# Make a copy of the table array
			$tbl = $table;

			# If the entire order-by is just a string (and there is no col value, other than a numeric key), use it as is
			if(is_numeric($col) && !in_array(strtoupper($dir), ['ASC', 'DESC'])){
				$order_by[] = $dir;
				continue;
			}

			# The direction variable can also be an array if the table is not the main table [tbl_alias, col, dir]
			if(is_array($dir) && count($dir) == 3){
				[$tbl_alias, $col, $dir] = $dir;

				# Ensure the table exists in the database
				if(!$tbl = $this->tableAliasExists($tbl_alias)){
					throw new mysqli_sql_exception("The table alias {$tbl_alias} doesn't seem to exist in this query.");
				}

				# Set the table as a table that has an order
				$this->setTableAliasWithOrder($tbl_alias);

				$order_by[] = "`{$tbl_alias}`.`{$col}` {$dir}";
				continue;
			}

			$dir = strtoupper($dir);

			if(!in_array($dir, ["ASC", "DESC"])){
				throw new mysqli_sql_exception("Order by directions have to either be ASC or DESC. <code>{$dir}</code> is not an recognised value.");
			}

			# Column
			if(($key = array_search($col, array_column($columns ?: [], 'name'), true)) !== false){
				//if the column being ordered is the name of a column

				# Set the table as a table that has an order
				$this->setTableAliasWithOrder($columns[$key]['table_alias']);

				$order_by[] = "`{$columns[$key]['table_alias']}`.`$col` {$dir}";
				continue;
			}

			# Alias
			if(($key = array_search($col, array_column($columns ?: [], 'alias'), true)) !== false){
				//if the column being ordered is the alias of a column

				# Set the table as a table that has an order
				$this->setTableAliasWithOrder($table['alias']);

				$order_by[] = "`$col` {$dir}";
				continue;
			}

			# "Hidden" column
			if($this->columnExists($tbl, $col)){
				//If the table to order by is not part of the columns to display, but is still a valid column

				# Set the table as a table that has an order
				$this->setTableAliasWithOrder($table['alias']);

				$order_by[] = "`{$tbl['alias']}`.`{$col}` {$dir}";
				continue;
			}
		}

		return $order_by;
	}

	/**
	 * Generates a standard SQL UPDATE query.
	 * @return string
	 */
	protected function generateUpdateSQL(): string
	{
		$query[] = "UPDATE `{$this->table['db']}`.`{$this->table['name']}` AS `{$this->table['alias']}`";
		$query[] = $this->getJoinsSQL();
		$query[] = $this->getSetSQL();
		$query[] = $this->getWhereSQL();
		$query[] = $this->getLimitSQL();
		return implode("\r\n", array_filter($query));
	}

	/**
	 * Gets all the variables formatted to be set in a UPDATE query.
	 * @return string
	 */
	protected function getSetSQL(): string
	{
		$strings = [];

		foreach(reset($this->set) as $col => $val){
			# Make sure the column is part of the accepted set
			if(is_string($col) && !str::in_array_ci($col, $this->columns)){
				// Column names are case insensitive
				continue;
			}

			# "db.table.col = 'complete comparison'"
			if(is_numeric($col) && is_string($val)){
				/**
				 * If $col is numeric, meaning it doesn't contain
				 * a string (column name), and $val is a string,
				 * assume $val is a set command
				 */
				$strings[] = $val;
				continue;
			}

			# "JSON_col" => "val"
			// When a single value is passed to a JSON column, that should have been encapsulated as an array
			if(is_string($col) && $this->isColumnJson($this->table, $col) && !is_array($val) && strlen($val) && !str::isJson($val)){
				# Convert the value to be an array
				$val = [$val];
				# Which in turn will convert the array to JSON
				$val = $this->formatInsertVal($this->table, $col, $val);
				$strings[] = "`{$this->table['alias']}`.`$col` = {$val}";
				continue;
			}

			# "JSON_col" => array() and array[0] is NOT a JSON function
			// Experimental, should be able to take over from below at least with straight JSON import
			if(is_string($col) && is_array($val) && $this->isColumnJson($this->table, $col) && !$this->isJsonFunction($val[0])){
				$val = $this->formatInsertVal($this->table, $col, $val);
				$strings[] = "`{$this->table['alias']}`.`$col` = {$val}";
				continue;
			}

			# "col" => ["JSON", [array]] (array will be formatted as json and inserted if col is json)
			if(is_string($col) && is_array($val) && (count($val) == 2) && $this->isJsonFunction($val[0])){
				$val = $this->formatInsertVal($this->table, $col, $val[1]);
				$strings[] = "`{$this->table['alias']}`.`$col` = {$val}";
				continue;
			}

			# "col" => ["JSON_ARRAY_APPEND", path, string] (array will be formatted as json and inserted if col is json)
			if(is_string($col) && is_array($val) && (count($val) == 3) && $this->isJsonFunction($val[0])){
				[$json_function, $path, $val] = $val;
				$json_function = strtoupper($json_function);
				$path = $path ?: '$';
				$val = $this->formatInsertVal($this->table, $col, $val);
				$strings[] = "{$json_function}(`{$this->table['alias']}`.`$col`, '{$path}', {$val})";
				continue;
			}

			# "col" => ["tbl_alias", "tbl_col"]
			if(is_string($col) && is_array($val) && (count($val) == 2)){
				[$tbl_alias, $tbl_col] = $val;

				# Both values have to exist
				if(!$tbl_alias || !$tbl_col){
					continue;
				}

				# Ensure table alias exists
				if(!$tbl = $this->tableAliasExists($tbl_alias)){
					continue;
				}

				# Get an update (at times parent_aliases are prefixed)
				$tbl_alias = $tbl['alias'];

				$strings[] = "`{$this->table['alias']}`.`{$col}` = `{$tbl_alias}`.`{$tbl_col}`";
				continue;
			}

			# "col" => ["tbl_db", "tbl_name", "tbl_col"]
			if(is_string($col) && is_array($val) && (count($val) == 3)){
				[$tbl_db, $tbl_name, $tbl_col] = $val;

				# Ensure the counterpart also exists
				if(!$this->columnExists(["db" => $tbl_db, "name" => $tbl_name], $tbl_col)){
					continue;
				}

				$strings[] = "`{$this->table['alias']}`.`{$col}` = `{$this->getDbAndTableString($tbl_db,$tbl_name)}`.`{$tbl_col}`";
				/**
				 * In cases where the same table from the same database
				 * is referenced, and tbl_db + tbl_name are given,
				 * the assumption is that it's the first table that is
				 * referenced here.
				 */
				continue;
			}

			# "col" => ["tbl_db", "tbl_name", "tbl_col", "calc"]
			if(is_string($col) && is_array($val) && (count($val) == 4)){
				[$tbl_db, $tbl_name, $tbl_col, $calc] = $val;

				# Ensure the counterpart also exists
				if(!$this->columnExists(["db" => $tbl_db, "name" => $tbl_name], $tbl_col)){
					continue;
				}

				/**
				 * Calc is any suffixed calculation text value to
				 * perform on the value. Is used by the re-ordering method
				 * to shift values up or down.
				 */

				$strings[] = "`{$this->table['alias']}`.`{$col}` = `{$this->getDbAndTableString($tbl_db,$tbl_name)}`.`{$tbl_col}` {$calc}";
				/**
				 * In cases where the same table from the same database
				 * is referenced, and tbl_db + tbl_name are given,
				 * the assumption is that it's the first table that is
				 * referenced here.
				 */
				continue;
			}

			# "col" => ["tbl_db", "tbl_name", "tbl_col", "pre", "post"]
			if(is_string($col) && is_array($val) && (count($val) == 5)){
				[$tbl_db, $tbl_name, $tbl_col, $pre, $post] = $val;

				# Ensure the counterpart also exists
				if(!$this->columnExists(["db" => $tbl_db, "name" => $tbl_name], $tbl_col)){
					continue;
				}

				/**
				 * The pre and post vars constitute a
				 * free-form format for complex requests,
				 * like DATE_ADD().
				 * Any of the values can be NULL
				 */

				$strings[] = "`{$this->table['alias']}`.`{$col}` = {$pre}`{$this->getDbAndTableString($tbl_db,$tbl_name)}`.`{$tbl_col}`{$post}";
				/**
				 * In cases where the same table from the same database
				 * is referenced, and tbl_db + tbl_name are given,
				 * the assumption is that it's the first table that is
				 * referenced here.
				 */
				continue;
			}

			# "col" => "val",
			$val = $this->formatInsertVal($this->table, $col, $val);
			$strings[] = "`{$this->table['alias']}`.`$col` = {$val}";
		}

		if(!$strings){
			// Something has gone wrong, as there are no columns to update
			throw new \Exception("No valid columns were found to update with the provided set array: " . str::var_export($this->set, true));
		}

		return "SET\r\n\t" . implode(",\r\n\t", $strings);
	}

	/**
	 * Checks to see if the database and table exist.
	 *
	 * @param array $table
	 *
	 * @return bool
	 */
	protected function verifyTableArray(array $table): bool
	{
		# Check if the table is a CTE
		if($this->ctes[$table['name']]){
			return true;
		}

		# Ensure the database exists
		if($table["db"] && !$this->dbExists($table["db"], $table['name'])){
			throw new mysqli_sql_exception("The database <code>{$table["db"]}</code> doesn't seem to exists or the current user does not have access to it.");
		}

		# Ensure the table exists in the database
		if($this->tableExists($table["db"], $table["name"], $table['is_tmp'])){
			//If the table exists in the given database, pencils down
			return true;
		}

		# Query to find the table across _all_ databases
		if(!$dbs = $this->getSchemasFromTableName($table["name"])){
			// If the table can't be found _anywhere_ return an exception
			throw new mysqli_sql_exception("Cannot find the <code>{$table["name"]}</code> table anywhere in the database, or the current user does not have access to it.");
		}

		# Show them how they got there
		Log::getInstance()->error([
			"message" => str::pre(str::backtrace(true)),
		]);

		# As the table _is_ found (but in a different database), give the user a different exception
		throw new mysqli_sql_exception("The <code>{$table["name"]}</code> table can be found in the <code>" . str::oxfordImplode($dbs) . "</code> " . str::pluralise_if($dbs, "database") . ", not the <code>{$table["db"]}</code> database. Please address.");
	}

	/**
	 * Given a table name, will return an array of schema names
	 * where the table exists, or NULL, if it doesn't exist.
	 * This is used to find tables across all databases.
	 *
	 * @param string $table_name
	 *
	 * @return array|null
	 * @throws Exception
	 */
	public function getSchemasFromTableName(string $table_name): ?array
	{
		# Query to find the table across _all_ databases
		$query = "
		select
		  `TABLE_SCHEMA` as 'db'
		from
		  `information_schema`.`tables`
		where
		  `TABLE_TYPE` IN ('BASE TABLE', 'VIEW')
		  and `TABLE_SCHEMA` not in (
			'information_schema',
			'mysql',
			'performance_schema',
			'sys'
		  )
		  and `TABLE_NAME` = '{$table_name}'
		";

		$sql = new Run($this->mysqli);
		$result = $sql->run($query);

		return array_column($result['rows'] ?: [], "db");
	}

	public function getTableNamesFromSchema(string $schema): ?array
	{
		$query = "
		SELECT `TABLE_NAME`
		FROM `information_schema`.`tables`
		WHERE `TABLE_SCHEMA` = '{$schema}'
		AND `TABLE_TYPE` IN ('BASE TABLE', 'VIEW')
		";

		$sql = new Run($this->mysqli);
		$result = $sql->run($query);

		return array_column($result['rows'] ?: [], "TABLE_NAME");
	}

	/**
	 * Doest $db exist (and has this user access to it)?
	 * Can be called multiple times, will only query the
	 * database once and store the results for future use.
	 *
	 * @param string $db
	 *
	 * @return bool
	 */
	protected function dbExists(string $db, ?string $table = NULL): bool
	{
		# Account for meta tables that are not in the INFORMATION_SCHEMA database
		if(in_array($db, ["INFORMATION_SCHEMA"])){
			throw new \Exception("Meta databases like the <code>INFORMATION_SCHEMA</code> can only be accessed through the <code>run()</code> method.");
		}

		$db = str::i($db);

		$this->loadDatabaseMetadata($db, $table);
		return (bool)$this->meta[$db];
	}

	/**
	 * Does $table exist in $db (and has this user access to it)?
	 * Can be called multiple times, will only query the
	 * database once and store the results for future use.
	 *
	 * @param string $db
	 * @param string $table
	 *
	 * @return bool
	 */
	public function tableExists(?string $db, string $table, ?bool $is_tmp = false): bool
	{
		# Clean the table name
		$table = str::i($table);

		# Temporary tables have a different path
		if($is_tmp){
			$this->loadTmpTableMetadata($table);
			return (bool)$this->meta["tmp"][$table];
		}

		# Clean the database name
		$db = str::i($db);

		$this->loadDatabaseMetadata($db, $table);
		return (bool)$this->meta[$db][$table];
	}

	/**
	 * Does the given column exist in the given table?
	 *
	 * Will rarely, if ever, call an SQL query, because all the columns
	 * will be logged by the tableExists() method.
	 *
	 * @param array       $table
	 * @param string|null $col
	 *
	 * @return bool
	 * @throws BadRequest
	 */
	public function columnExists(array $table, ?string $col): bool
	{
		# Ensure there is a column
		if(!$col){
			return false;
		}

		# Clean the column name
		if(!$col = str::i($col)){
			return false;
		}

		# Clean the table name
		if(!$table['name'] = str::i($table['name'])){
			return false;
		}

		# CTEs have to be treated differently
		if($table['is_cte']){
			# Go through each CTE column and see if the name matches
			foreach($this->ctes[$table['name']]['columns'] as $column){
				# If the column passed is just the name, compare that
				if(is_string($column)){
					if($col == $column){
						return true;
					}
				}
				# If there is a match on name or alias, we're good
				else if(in_array($col, [$column['name'], $column['alias']])){
					return true;
				}
			}
			return false;
		}

		# Temporary tables have a different path
		if($table['is_tmp']){
			$this->loadTmpTableMetadata($table['name']);
			return (bool)$this->meta["tmp"][$table['name']][$col];
		}

		# Sub-queries have to be treated differently
		if($table['sub_query']){
			if($table['columns']){
				foreach($table['columns'] as $column){
					if(in_array($col, [$column['name'], $column['alias']])){
						return true;
					}
				}
			}
			return false;
		}

		# Clean the database name
		$table['db'] = str::i($table['db']);

		# If none is supplied, assume the generic db
		$table['db'] = $table['db'] ?: $_ENV['db_database'];

		$this->loadDatabaseMetadata($table['db'], $table['name']);
		if(!empty($this->meta[$table['db']][$table['name']][$col])){
			return true;
		}

		$cache_key = strtolower("{$table['db']}.{$table['name']}.{$col}");
		if(empty(self::$missingColumnRefreshAttempts[$cache_key])){
			self::$missingColumnRefreshAttempts[$cache_key] = true;
			$this->loadDatabaseMetadata($table['db'], $table['name'], true);
		}

		return (bool)$this->meta[$table['db']][$table['name']][$col];
	}

	/**
	 * Checks to see if a table alias exists.
	 *
	 * @param $alias
	 *
	 * @return array|NULL returns the entire table array
	 */
	protected function tableAliasExists($alias): ?array
	{
		if($alias == $this->table['alias']){
			return $this->table;
		}

		if(!$this->join){
			return NULL;
		}

		foreach($this->join as $type => $joins){
			foreach($joins as $join){
				# If the alias is the same as a joined table alias
				if($alias == $join['table']['alias']){
					return $join['table'];
				}

				# if the alias PREFIXED with the parent alias of the joined table is the same as he joined table alias
				if($join['table']['parent_alias']){
					if("{$join['table']['parent_alias']}.{$alias}" == $join['table']['alias']){
						return $join['table'];
					}
				}
			}
		}

		return NULL;
	}

	/**
	 * Check to see if there where conditions have been included,
	 * once you ignore the "`remove` IS NULL" condition.
	 * Does so by counting the number of conditions in total,
	 * and checking if that number is higher than the number of
	 * "`remove` IS NULL" conditions.
	 * @return bool
	 */
	protected function whereConditionsExist(): bool
	{
		if(!$where = $this->getAllWhereConditions()){
			return false;
		}

		foreach($where as $type => $conditions){
			$conditions_count += count($conditions);
		}

		# From the main table
		$removed_conditions = $this->table['include_removed'] ? 0 : 1;

		# From any joins
		if(is_array($this->join)){
			foreach($this->join as $join_type => $joins){
				foreach($joins as $join){
					$removed_conditions += $join['table']['include_removed'] ? 0 : 1;
				}
			}
		}

		if($conditions_count > $removed_conditions){
			return true;
		}

		return false;
	}

	/**
	 * Returns a list of columns a user is NOT allowed to update.
	 *
	 * @param string $table
	 *
	 * @return array
	 */
	public function getTableColumnsUsersCannotUpdate(string $table): array
	{
		return array_merge(["{$table}_id"], $this->meta_columns);
	}
}
