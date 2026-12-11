<?php


namespace App\Common\SQL\Info;

use App\Common\SQL\Factory;
use App\Common\SQL\mySQL\mySQL;
use App\Common\str;

/**
 * Query results cached by the Info() class are kept in
 * process memory (Info::$cached_queries) only, never in
 * $_SESSION. Session data is written to the session store
 * (files by default) whenever a session is closed or a
 * request ends early, and cached rows can hold secrets,
 * such as decrypted OAuth tokens.
 *
 * Results cached in the session by older code are dropped
 * here, the first time this file is loaded in a request.
 */
unset($_SESSION['cached_queries']);

/**
 * Class Info
 * @package App\Common\SQL\Info
 */
class Info {
	/**
	 * The Info() instance.
	 *
	 * @var Info
	 */
	private static $instance;

	/**
	 * Contains all cached results.
	 *
	 * @var array
	 */
	public $info = [];

	/**
	 * Results of queries run through Info(), keyed by fingerprint.
	 * Lives for the current process (one web request, or until
	 * flushCache() in a long-running CLI process). Deliberately
	 * NOT stored in $_SESSION, as rows can hold secrets.
	 *
	 * @var array
	 */
	private static array $cached_queries = [];

	/**
	 * @var mySQL
	 */
	protected $sql;

	/**
	 * The constructor is private so that the class
	 * can be run in static mode.
	 *
	 * Cloning and wakeup are also set to private to prevent
	 * cloning and unserialising of the Info() object.
	 */
	private function __construct()
	{
		$this->sql = Factory::getInstance();
	}

	private function __clone()
	{
	}

	public function __wakeup()
	{
	}

	/**
	 * Checks to see if an instance of Info()
	 * already exists, if not creates it,
	 * and returns it.
	 *
	 * @return Info
	 */
	public static function getInstance()
	{
		if(!self::$instance){
			self::$instance = new Info();
		}
		return self::$instance;
	}

	/**
	 * @param             $a
	 * @param string|null $rel_id
	 * @param bool|null   $refresh If set to TRUE, will ignore any cached results.
	 *
	 * @return array|string|null
	 * @throws \Exception
	 */
	public function getInfo($a, ?string $rel_id = NULL, ?bool $refresh = NULL, ?array $joins = NULL, ?bool $return_query = NULL)
	{
		if(is_string($a)){
			$a = [
				"rel_table" => $a,
				"rel_id" => $rel_id,
			];
		}

		if(!is_array($a)){
			throw new \Exception("Only arrays or strings can be fed to the first value of the <code>info</code> method. You tried to pass a " . gettype($a) . ": " . var_export($a, true));
		}

		# Clean up the request variables
		$a = $this->cleanVars($a);

		# Get the fingerprint for this query
		$fingerprint = $this->generateFingerprint([$a, $joins]);

		if(!$refresh){
			//If force refresh is not set

			# Get cached results if they exist
			$cached_results = $this->getCachedResults($fingerprint);
			// Will return false if no results are found

			if($cached_results !== false){
				// If cached results were found (NOT false)
				return $cached_results;
			}

			$_SESSION['no_cache_found'][$fingerprint]++;
		}

		if(is_array($a['rel_table'])){
			$parent_class = $a['rel_table']['name'];
		}
		else {
			$parent_class = $a['rel_table'];
		}

		if($a['grandparent_class']){
			$grandparent_class = $a['grandparent_class'];
		}
		else if($a['rel_db']){
			$grandparent_class = $a['rel_db'];
		}

		# If a custom Info class exists for the rel_table, use it.
		if($class_path = str::findClass("Info", $parent_class, $grandparent_class)){
			$rows = $this->customProcess($class_path, $a, $joins, $return_query);
		}

		# If a custom Info class does not exist, use the generic process.
		else {
			$rows = $this->genericProcess($a, $return_query);
		}

		if($return_query){
			return $rows;
		}

		# Store the cached results
		$this->setCachedResults($a, $fingerprint, $rows);

		# If there aren't any actual results
		if(!$rows){
			return NULL;
		}

		/**
		 * As rel_id and limit=1 are stripped out to always
		 * return a numerical array, if either were
		 * part of the original request, re-instate the limits
		 * by only returning the first (and most probably only)
		 * result.
		 */
		if(($a['limit'] == 1) || $a['rel_id']){
			return reset($rows);
		}

		return $rows;
	}

	/**
	 * If there is no custom process, just run it thru select.
	 * Why you ask?
	 * The benefit of using $this->info() is caching (which
	 * could be a double edged sword if results change),
	 * and ability to write uniform code even when rel_table is not known.
	 *
	 * @param array $a
	 *
	 * @return array|bool|mixed|string
	 */
	private function genericProcess(array $a, ?bool $return_query = NULL)
	{
		# Set a generic order by, unless one has been passed
		$a['order_by'] = $a['order_by'] ?: [
			"order" => "ASC",
			"title" => "ASC",
		];

		# Run the SQL query
		if(!$rows = $this->sql->select($a, $return_query)){
			return false;
		}

		if($return_query){
			return $rows;
		}

		# Ensure rows array is numerical
		$this->ensureRowsAreNumerical($a, $rows);

		return $rows;
	}

	/**
	 * If only one row was requested, and
	 * the select() method returned an associative
	 * array containing that one row, return
	 * a numeric array to ensure consistency
	 * with the custom methods.
	 *
	 * The one row limit will be imposed before
	 * the row is sent to the user.
	 *
	 * @param array $a
	 * @param array $rows
	 */
	private function ensureRowsAreNumerical(array $a, array &$rows): void
	{
		if($a['limit'] == 1){
			$rows = [$rows];
		}
	}

	/**
	 * If the rel_table has a custom Info() class, use it.
	 *
	 * @param string $class_path
	 * @param array  $a
	 *
	 * @return array|bool|mixed|string
	 */
	private function customProcess(string $class_path, array $a, ?array $joins = NULL, ?bool $return_query = NULL)
	{
		# Fatten the variable array
		$class_path::prepare($a, $joins);

		# Run the SQL query
		if(!$rows = $this->sql->select($a, $return_query)){
			return false;
		}

		if($return_query){
			return $rows;
		}

		# Ensure rows array is numerical
		$this->ensureRowsAreNumerical($a, $rows);

		# Go thru each row
		foreach($rows as $id => $row){
			# Format the data (optional)
			$class_path::format($row);
			$rows[$id] = $row;
		}

		return $rows;
	}

	/**
	 * @param $a
	 *
	 * @return mixed
	 */
	private function cleanVars($a)
	{
		if($a['table']){
			$a['rel_table'] = $a['table'];
		}
		else if($a['rel_table']){
			$a['table'] = $a['rel_table'];
		}
		if($a['db']){
			$a['rel_db'] = $a['db'];
		}
		else if($a['rel_db']){
			$a['db'] = $a['rel_db'];
		}
		# We need to force a numerical array result even if only one row is expected
		if($a['rel_id']){
			$a['where']["{$a['table']}_id"] = $a['where']["{$a['table']}_id"] ?: $a['rel_id'];
		}
		return $a;
	}

	/**
	 * Clears the cache of stored SQL requests.
	 * Useful for long cron jobs.
	 *
	 * @return bool
	 */
	public function clearCache()
	{
		$this->info = [];
		self::flushCache();
		return true;
	}

	/**
	 * Empties the cache of query results without needing an
	 * Info() instance (and therefore without a DB connection).
	 *
	 * @return void
	 */
	public static function flushCache(): void
	{
		self::$cached_queries = [];

		# Drop anything older code may have cached in the session
		unset($_SESSION['cached_queries']);
	}

	/**
	 * Will return cached results if they exist.
	 * A valid cached result could also be NULL.
	 *
	 * Will return FALSE if no cache exists.
	 *
	 * @param string $fingerprint
	 *
	 * @return mixed
	 */
	private function getCachedResults(string $fingerprint)
	{
		if(array_key_exists($fingerprint, self::$cached_queries)){
			//If the cached result exists, return it
			return self::$cached_queries[$fingerprint];
		}

		# Otherwise, return false
		return false;
	}

	/**
	 * Store the information requested results, so that if future requests
	 * are for the same data, the cached results are returned instead.
	 *
	 * @param array      $a
	 * @param string     $fingerprint
	 * @param            $results
	 *
	 * @return mixed
	 */
	public function setCachedResults(array $a, string $fingerprint, $results): void
	{
		if(($a['limit'] == 1 || $a['rel_id']) && str::isNumericArray($results)){
			self::$cached_queries[$fingerprint] = reset($results) ?: NULL;
		}

		else {
			self::$cached_queries[$fingerprint] = $results ?: NULL;
		}
	}

	/**
	 * Creates a fingerprint from the array of metadata about the information required.
	 * The fingerprint is used to identify if the exact same request has been
	 * processed already as part of the same AJAX call. In which case, the cached
	 * value will be used instead.
	 *
	 * @param $a
	 *
	 * @return string
	 */
	public function generateFingerprint($a)
	{
		return md5(json_encode($a));
	}
}