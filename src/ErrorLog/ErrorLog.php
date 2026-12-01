<?php


namespace App\Common\ErrorLog;

use App\Common\Prototype;
use App\Common\str;
use App\UI\Button;
use App\UI\Icon;
use App\UI\Page;
use App\UI\Table;

/**
 * Class ErrorLog
 * @package App\Common\ErrorLog
 */
class ErrorLog extends Prototype {
	/**
	 * Maximum number of characters to display of an error message.
	 */
	const MAX_ERROR_BODY_LENGTH = 5000;
	const DEFAULT_PAGE_LENGTH = 10;
	const MAX_PAGE_LENGTH = 100;
	private const FILTER_COLUMNS = [
		"error_log_id",
		"title",
		"created_by",
		"rel_table",
		"action",
		"subdomain",
		"issue_tracker_id",
		"connection_id",
		"code",
	];
	private const ANONYMOUS_FILTER_COLUMNS = [
		"anonymous_fingerprint",
		"anonymous_ip",
	];

	/**
	 * @param bool|null $output_to_email
	 *
	 * @return Card
	 */
	public function card(?bool $output_to_email = NULL)
	{
		return new Card($output_to_email);
	}

	/**
	 * @return Modal
	 */
	public function modal()
	{
		return new Modal();
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function unresolved($a)
	{
		extract($a);

		if(!$this->user->is("admin")){
			//Only admins have access
			return $this->accessDenied($a);
		}

		$page = new Page([
			"title" => "Unresolved errors",
			"icon" => [
				"type" => "thick",
				"name" => Icon::get("error"),
			],
		]);

		# URL decode the variables
		if($a['vars']){
			foreach($a['vars'] as $key => $val){
				$a['vars'][$key] = rawurldecode($val);
			}
		}

		$page->setGrid([[
			"sm" => 4,
			"html" => $this->card()->errorsByType($a),
		], [
			"sm" => 4,
			"html" => $this->card()->errorsByUser($a),
		], [
			"sm" => 4,
			"html" => $this->card()->errorsByReltable($a),
		]]);

		$page->setGrid([
			"html" => $this->card()->errors($a),
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function resolved($a)
	{
		extract($a);

		if(!$this->user->is("admin")){
			//Only admins have access
			return $this->accessDenied($a);
		}

		$page = new Page([
			"title" => "Resolved errors",
			"icon" => [
				"type" => "light",
				"name" => Icon::get("error"),
			],
		]);

		# UrlDEcode the variables
		if($a['vars']){
			foreach($a['vars'] as $key => $val){
				$a['vars'][$key] = urldecode($val);
			}
		}

		$page->setGrid([[
			"html" => $this->card()->errorsByType($a),
		], [
			"html" => $this->card()->errorsByUser($a),
		], [
			"html" => $this->card()->errorsByReltable($a),
		]]);

		$page->setGrid([
			"html" => $this->card()->errors($a),
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function all($a)
	{
		extract($a);

		if(!$this->user->is("admin")){
			//Only admins have access
			return $this->accessDenied($a);
		}

		$page = new Page([
			"title" => "All errors",
			"icon" => [
				"type" => "duotone",
				"name" => Icon::get("errors"),
			],
		]);

		# UrlDEcode the variables
		if($a['vars']){
			foreach($a['vars'] as $key => $val){
				$a['vars'][$key] = urldecode($val);
			}
		}

		$page->setGrid([[
			"html" => $this->card()->errorsByType($a),
		], [
			"html" => $this->card()->errorsByUser($a),
		], [
			"html" => $this->card()->errorsByReltable($a),
		]]);

		$page->setGrid([
			"html" => $this->card()->errors($a),
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function linkToExistingIssue($a)
	{
		extract($a);

		if(!$this->user->is("admin")){
			//Only admins have access
			return $this->accessDenied();
		}

		$issue = $this->sql->select([
			"table" => $rel_table,
			"id" => $rel_id,
		]);

		$a['vars'] = array_merge($a['vars'] ?: [], $issue ?: []);

		$this->output->modal($this->modal()->linkToExistingIssue($a));

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/**
	 * Load one of the three error-summary AG Grids after the page has rendered.
	 */
	public function getBreakdown(array $a): bool
	{
		str::replaceNullStrings($a);

		if(!$this->user->is("admin")){
			return $this->accessDenied($a);
		}
		# These read-only requests may run together; do not serialize them on the PHP session lock.
		if(session_status() === PHP_SESSION_ACTIVE){
			session_write_close();
		}

		$vars = str::urldecode($a['vars'] ?: []);
		$breakdown = $vars['breakdown'] ?? NULL;
		if(!in_array($breakdown, ["type", "user", "route"], true)){
			throw new \InvalidArgumentException("An invalid error-log breakdown was requested.");
		}

		$where = $this->getErrorsWhere($vars);
		switch($breakdown) {
		case "type":
			$results = $this->sql->select([
				"columns" => [
					"Type" => "title",
					"Errors" => ["count", "error_log_id"],
				],
				"table" => "error_log",
				"where" => $where,
				"order_by" => ["Errors" => "DESC"],
			]) ?: [];
			break;

		case "user":
			$results = $this->getActorBreakdown($where);
			break;

		default:
			$results = $this->sql->select([
				"columns" => [
					"rel_table",
					"action",
					"Errors" => ["count", "error_log_id"],
				],
				"table" => "error_log",
				"where" => $where,
				"order_by" => ["Errors" => "DESC"],
			]) ?: [];
		}
		if($results && !str::isNumericArray($results)){
			$results = [$results];
		}
		if($breakdown == "user"){
			$this->addUsersToActorBreakdown($results);
		}

		$rows = $this->getBreakdownRows($results, $breakdown, $vars);
		$count = count($rows);
		Table::compressAndSetOutputVars([
			"id" => (string)($vars['id'] ?? ""),
			"rows" => $rows ?: NULL,
			"batch" => [
				"request_id" => $vars['ag_grid_request_id'] ?? NULL,
				"initial" => true,
				"append" => false,
				"complete" => true,
				"loaded" => $count,
				"total" => $count,
			],
		]);

		return true;
	}

	/**
	 * Aggregate authenticated users directly, then aggregate anonymous errors by their
	 * preferred fingerprint/IP/connection identifier in SQL. This avoids materialising
	 * every anonymous connection in PHP before consolidating it.
	 */
	private function getActorBreakdown(array $where): array
	{
		$user_where = $where;
		$user_where[] = ["created_by", "IS NOT", NULL];
		$users = $this->sql->select([
			"columns" => [
				"created_by",
				"Errors" => ["count", "error_log_id"],
			],
			"table" => "error_log",
			"where" => $user_where,
		]) ?: [];
		if($users && !str::isNumericArray($users)){
			$users = [$users];
		}

		$fingerprint = "COALESCE(NULLIF(CAST(`current_connection`.`fingerprint` AS CHAR), ''), NULLIF(CAST(`archived_connection`.`fingerprint` AS CHAR), ''))";
		$ip = "COALESCE(NULLIF(`current_connection`.`ip`, ''), NULLIF(`archived_connection`.`ip`, ''))";
		$identity_filter = "CASE WHEN {$fingerprint} IS NOT NULL THEN 'anonymous_fingerprint' WHEN {$ip} IS NOT NULL THEN 'anonymous_ip' ELSE 'connection_id' END";
		$identity_value = "COALESCE({$fingerprint}, {$ip}, `error_log`.`connection_id`)";
		$anonymous_where = $where;
		$anonymous_where[] = ["created_by", "IS", NULL];
		$anonymous = $this->sql->select([
			"columns" => [
				"identity_filter" => [$identity_filter],
				"identity_value" => [$identity_value],
				"Errors" => ["sum", "Errors"],
			],
			# The outer error_log alias is a derived table containing only connection_id
			# and Errors, so it has no soft-delete column of its own.
			"include_removed" => true,
			# Collapse the indexed error rows to one row per connection before joining
			# connection metadata. The outer query then merges those connections by identity.
			"table" => [
				"sub_query" => true,
				"table" => "error_log",
				"columns" => [
					"connection_id",
					"Errors" => ["count", "error_log_id"],
				],
				"where" => $anonymous_where,
			],
			"left_join" => [[
				"db" => "app",
				"table" => [
					"name" => "connection",
					"alias" => "current_connection",
				],
				"columns" => false,
				"on" => ["connection_id" => ["error_log", "connection_id"]],
			], [
				"db" => "log",
				"table" => [
					"name" => "connection",
					"alias" => "archived_connection",
				],
				"columns" => false,
				"on" => ["connection_id" => ["error_log", "connection_id"]],
			]],
		]) ?: [];
		if($anonymous && !str::isNumericArray($anonymous)){
			$anonymous = [$anonymous];
		}

		foreach($anonymous as &$row){
			$filter = $row['identity_filter'] ?: "connection_id";
			$value = $row['identity_value'] ?? NULL;
			$row['created_by'] = NULL;
			$row['anonymous_identity'] = [
				"filter" => $filter,
				"value" => $value,
				"label" => $this->getAnonymousIdentityLabel($filter, $value),
			];
		}
		unset($row);

		$results = array_merge($users, $anonymous);
		usort($results, static function(array $a, array $b): int{
			return (int)$b['Errors'] <=> (int)$a['Errors'];
		});

		return $results;
	}

	/** Resolve names for the already-aggregated authenticated user rows. */
	private function addUsersToActorBreakdown(array &$results): void
	{
		$user_ids = array_values(array_unique(array_filter(array_column($results, "created_by"))));
		$users_by_id = [];
		if($user_ids){
			$users = $this->sql->select([
				"table" => "user",
				"columns" => ["user_id", "first_name", "last_name"],
				"where" => [["user_id", "IN", $user_ids]],
			]) ?: [];
			if($users && !str::isNumericArray($users)){
				$users = [$users];
			}
			foreach($users as $user){
				$users_by_id[$user['user_id']] = $user;
			}
		}
		foreach($results as &$row){
			$user_id = $row['created_by'] ?: NULL;
			$user = $users_by_id[$user_id] ?? [];
			$row['user.user_id'] = $user_id;
			$row['user.first_name'] = $user['first_name'] ?? NULL;
			$row['user.last_name'] = $user['last_name'] ?? NULL;
		}
		unset($row);
	}

	private function getAnonymousIdentityLabel(string $filter, $value): string
	{
		if($value === NULL || $value === ""){
			return "No anonymous identifier";
		}

		$prefix = [
			"anonymous_fingerprint" => "FP",
			"anonymous_ip" => "IP",
			"connection_id" => "CO",
		][$filter] ?? "CO";

		return "{$prefix} {$value}";
	}

	/**
	 * Resolve connection metadata from the hot table first, then its archive.
	 * Queries are chunked so a large anonymous population does not create one huge IN list.
	 *
	 * @return array<string,array>
	 */
	private function getConnectionsById(array $connection_ids): array
	{
		$connection_ids = array_values(array_unique(array_filter($connection_ids)));
		$connections_by_id = [];

		foreach(array_chunk($connection_ids, 500) as $id_chunk){
			foreach(["app", "log"] as $db){
				$connections = $this->sql->select([
					"db" => $db,
					"table" => "connection",
					"columns" => ["connection_id", "ip", "fingerprint"],
					"where" => [["connection_id", "IN", $id_chunk]],
					"include_meta" => true,
				]) ?: [];
				if($connections && !str::isNumericArray($connections)){
					$connections = [$connections];
				}
				foreach($connections as $connection){
					$connection_id = $connection['connection_id'] ?? NULL;
					if($connection_id && !isset($connections_by_id[$connection_id])){
						$connections_by_id[$connection_id] = $connection;
					}
				}
			}
		}

		return $connections_by_id;
	}

	/** Fingerprint is strongest, followed by IP and finally the connection UUID. */
	private function getPreferredAnonymousIdentity(?array $connection, ?string $connection_id = NULL): array
	{
		if($connection['fingerprint'] ?? NULL){
			return [
				"filter" => "anonymous_fingerprint",
				"value" => (string)$connection['fingerprint'],
				"label" => "FP {$connection['fingerprint']}",
			];
		}
		if($connection['ip'] ?? NULL){
			return [
				"filter" => "anonymous_ip",
				"value" => (string)$connection['ip'],
				"label" => "IP {$connection['ip']}",
			];
		}
		if($connection_id){
			return [
				"filter" => "connection_id",
				"value" => $connection_id,
				"label" => "CO {$connection_id}",
			];
		}

		return [
			"filter" => "connection_id",
			"value" => NULL,
			"label" => "No anonymous identifier",
		];
	}

	private function getBreakdownRows(array $results, string $breakdown, array $vars): array
	{
		$rows = [];
		$page_action = in_array($vars['resolved'] ?? NULL, ["unresolved", "resolved", "all"], true)
			? $vars['resolved']
			: "all";
		$base_vars = array_intersect_key($vars, array_flip(array_merge(
			self::FILTER_COLUMNS,
			self::ANONYMOUS_FILTER_COLUMNS
		)));

		foreach($results as $index => $row){
			$errors = (int)$row['Errors'];
			switch($breakdown) {
			case "type":
				$type = $row['Type'] ?: NULL;
				$link_vars = array_merge($base_vars, ["title" => $type]);
				$label = $type ?: "(None)";
				$rows[] = [
					"id" => "type-" . md5((string)$type . "-{$index}"),
					"type" => $label,
					"type_link" => $this->encodeBreakdownLink($label, $page_action, $link_vars),
					"errors" => $errors,
					"errors_link" => $this->encodeBreakdownLink((string)$errors, $page_action, $link_vars),
				];
				break;

			case "user":
				$user_id = $row['user.user_id'] ?? NULL;
				$anonymous_identity = $row['anonymous_identity'] ?? NULL;
				$label = $user_id
					? (trim(($row['user.first_name'] ?? "") . " " . ($row['user.last_name'] ?? "")) ?: "User " . substr($user_id, 0, 8))
					: $anonymous_identity['label'];
				$link_vars = array_merge($base_vars, ["created_by" => $user_id]);
				if(!$user_id){
					foreach(self::ANONYMOUS_FILTER_COLUMNS as $filter_column){
						unset($link_vars[$filter_column]);
					}
					unset($link_vars['connection_id']);
					$link_vars[$anonymous_identity['filter']] = $anonymous_identity['value'];
				}
				$identity_modal = !$user_id && $anonymous_identity['value'] !== NULL && $anonymous_identity['value'] !== "";
				$user_link_vars = $identity_modal ? [
					"identity_type" => $anonymous_identity['filter'],
					"identity_value" => $anonymous_identity['value'],
				] : $link_vars;
				$rows[] = [
					"id" => "actor-" . md5((string)($user_id ?: $anonymous_identity['filter'] . ":" . $anonymous_identity['value']) . "-{$index}"),
					"user" => $label,
					"user_link" => $this->encodeBreakdownLink($label, $identity_modal ? "anonymousIdentity" : $page_action, $user_link_vars),
					"errors" => $errors,
					"errors_link" => $this->encodeBreakdownLink((string)$errors, $page_action, $link_vars),
				];
				break;

			default:
				$rel_table = $row['rel_table'] ?: NULL;
				$action = $row['action'] ?: NULL;
				$table_label = $rel_table ?: "(None)";
				$action_label = $action ?: "(None)";
				$table_vars = array_merge($base_vars, ["rel_table" => $rel_table]);
				$action_vars = array_merge($base_vars, ["action" => $action]);
				$route_vars = array_merge($base_vars, ["rel_table" => $rel_table, "action" => $action]);
				$rows[] = [
					"id" => "route-" . md5((string)$rel_table . "\0" . (string)$action . "-{$index}"),
					"table" => $table_label,
					"table_link" => $this->encodeBreakdownLink($table_label, $page_action, $table_vars),
					"action" => $action_label,
					"action_link" => $this->encodeBreakdownLink($action_label, $page_action, $action_vars),
					"errors" => $errors,
					"errors_link" => $this->encodeBreakdownLink((string)$errors, $page_action, $route_vars),
				];
			}
		}

		return $rows;
	}

	private function encodeBreakdownLink(string $label, string $action, array $vars): string
	{
		foreach($vars as $key => $value){
			$vars[$key] = $value === NULL ? "NULL" : rawurlencode((string)$value);
		}

		$hash = str::generate_uri([
			"rel_table" => "error_log",
			"action" => $action,
			"vars" => $vars,
		]);
		$html = '<a href="/' . htmlspecialchars($hash, ENT_QUOTES, "UTF-8") . '">'
			. htmlspecialchars($label, ENT_QUOTES, "UTF-8")
			. '</a>';

		return base64_encode($html);
	}

	/**
	 * Return one bounded batch for the on-demand error table.
	 *
	 * The default order uses a cursor so older pages do not repeatedly scan and
	 * discard every preceding row. Message bodies are deliberately projected to
	 * a small preview; the complete blob is available through message().
	 *
	 * @param $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function getErrors($a)
	{
		str::replaceNullStrings($a);

		if(!$this->user->is("admin")){
			//Only admins have access
			return $this->accessDenied();
		}

		$vars = str::urldecode($a['vars'] ?: []);
		$request = $this->getErrorsRequest($vars);
		$where = $this->getErrorsWhere($vars);
		$total_results = NULL;

		if(!$request['start']){
			$total_results = (int)$this->sql->select([
				"table" => "error_log",
				"where" => $where,
				"count" => "error_log_id",
			]);

			if(!$total_results){
				return $this->sendEmptyErrorsResponse($request['id']);
			}
		}

		$use_cursor = !$request['order_by_col']
			&& (!$request['start'] || $request['cursor']);
		if($use_cursor && $request['cursor']){
			$where[] = ["error_log_id", "<", $request['cursor']];
		}

		$rows_query = [
			"table" => "error_log",
			"columns" => [
				"error_log_id",
				"resolved",
				"title",
				"message" => ["LEFT(`error_log`.`message`, " . self::MAX_ERROR_BODY_LENGTH . ")"],
				"message_length" => ["OCTET_LENGTH(`error_log`.`message`)"],
				"subdomain",
				"rel_table",
				"rel_id",
				"action",
				"vars",
				"issue_tracker_id",
				"created",
				"created_by",
				"connection_id",
			],
			"where" => $where,
			"order_by" => $this->getErrorsOrderBy($request),
			"start" => $use_cursor ? 0 : $request['start'],
			"length" => $request['length'],
		];

		if($request['order_by_col'] == "user.first_name"){
			$rows_query['left_join'] = [[
				"table" => "user",
				"columns" => false,
				"on" => [
					"user_id" => ["error_log", "created_by"],
				],
			]];
		}

		$errors = $this->sql->select($rows_query) ?: [];
		if(!$errors){
			return $this->sendExhaustedErrorsResponse($request);
		}

		$this->addUsersToErrors($errors);
		$this->addConnectionsToErrors($errors);
		$last_error_log_id = end($errors)['error_log_id'];
		$rows = array_map(function(array $error){
			return $this->rowHandler($error);
		}, $errors);

		$output = [
			"id" => $request['id'],
			"start" => $request['start'] + count($rows),
			"row_count" => count($rows),
			"rows" => Table::generate($rows, $a, $request['start'] > 0, true),
			"order_by_col" => $request['order_by_col'],
			"order_by_dir" => strtolower($request['order_by_dir']),
		];
		if($total_results !== NULL){
			$output['total_results'] = $total_results;
		}
		if($use_cursor){
			$output['cursor'] = $last_error_log_id;
		}

		$this->output->function("onDemandResponse", $output);

		return true;
	}

	/**
	 * Fetch the complete message only after an administrator explicitly requests it.
	 */
	public function message(array $a): bool
	{
		if(!$this->user->is("admin")){
			return $this->accessDenied($a);
		}

		if(!$error = $this->sql->select([
			"table" => "error_log",
			"columns" => ["error_log_id", "title", "message", "created"],
			"id" => $a['rel_id'],
		])){
			throw new \RuntimeException("The requested error log entry could not be found.");
		}

		$this->output->modal($this->modal()->message($error));
		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/** Open the investigation modal for an anonymous fingerprint, IP, or connection ID. */
	public function anonymousIdentity(array $a): bool
	{
		str::replaceNullStrings($a);
		if(!$this->user->is("admin")){
			return $this->accessDenied($a);
		}

		$vars = str::urldecode($a['vars'] ?: []);
		$identity_type = $vars['identity_type'] ?? NULL;
		$identity_value = $vars['identity_value'] ?? NULL;
		if(!in_array($identity_type, ["anonymous_fingerprint", "anonymous_ip", "connection_id"], true)
			|| $identity_value === NULL || $identity_value === ""){
			throw new \InvalidArgumentException("A valid anonymous identity is required.");
		}

		$connections = $this->getAnonymousIdentityConnections($identity_type, (string)$identity_value);
		$connection_ids = array_values(array_unique(array_filter(array_column($connections, "connection_id"))));
		if($identity_type == "connection_id" && !$connection_ids){
			$connection_ids[] = (string)$identity_value;
		}

		$error_user_counts = [];
		$errors = $this->getAnonymousIdentityErrorSummary($connection_ids, $error_user_counts);
		$connection_user_counts = [];
		foreach($connections as $connection){
			if($connection['user_id'] ?? NULL){
				$user_id = $connection['user_id'];
				$connection_user_counts[$user_id] = ($connection_user_counts[$user_id] ?? 0) + 1;
			}
		}
		$user_ids = array_values(array_unique(array_merge(
			array_keys($connection_user_counts),
			array_keys($error_user_counts)
		)));
		$users = $this->getAnonymousIdentityUsers($user_ids, $connection_user_counts, $error_user_counts);
		$ip_details = $identity_type == "anonymous_ip"
			? $this->getAnonymousIpDetails((string)$identity_value)
			: [];

		$this->output->modal($this->modal()->anonymousIdentity(
			$identity_type,
			(string)$identity_value,
			$connections,
			$users,
			$errors,
			$ip_details
		));
		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/** Return matching connection records from both the live and archive databases. */
	private function getAnonymousIdentityConnections(string $identity_type, string $identity_value): array
	{
		$column = [
			"anonymous_fingerprint" => "fingerprint",
			"anonymous_ip" => "ip",
			"connection_id" => "connection_id",
		][$identity_type];
		$connections_by_id = [];

		foreach(["app" => "Current", "log" => "Archive"] as $db => $storage){
			$connections = $this->sql->select([
				"db" => $db,
				"table" => "connection",
				"columns" => "*",
				"where" => [$column => $identity_value],
				"include_meta" => true,
				"include_removed" => true,
			]) ?: [];
			if($connections && !str::isNumericArray($connections)){
				$connections = [$connections];
			}
			foreach($connections as $connection){
				$connection_id = $connection['connection_id'] ?? NULL;
				if(!$connection_id || isset($connections_by_id[$connection_id])){
					continue;
				}
				$connection['_storage'] = $storage;
				$connections_by_id[$connection_id] = $connection;
			}
		}

		$connections = array_values($connections_by_id);
		usort($connections, static function(array $a, array $b): int{
			$a_time = $a['created'] ?? $a['opened'] ?? "";
			$b_time = $b['created'] ?? $b['opened'] ?? "";
			return strcmp((string)$b_time, (string)$a_time);
		});

		return $connections;
	}

	/** Load only geolocation data already stored for this IP; never performs an external lookup. */
	private function getAnonymousIpDetails(string $ip): array
	{
		$details = $this->sql->select([
			"db" => "app",
			"table" => "geolocation",
			"columns" => "*",
			"where" => ["ip" => $ip],
			"include_meta" => true,
			"include_removed" => true,
		]) ?: [];
		if($details && !str::isNumericArray($details)){
			$details = [$details];
		}
		usort($details, static function(array $a, array $b): int{
			$a_time = $a['updated'] ?? $a['created'] ?? "";
			$b_time = $b['updated'] ?? $b['created'] ?? "";
			return strcmp((string)$b_time, (string)$a_time);
		});

		return $details;
	}

	/**
	 * Aggregate errors by type and route, keeping user associations for the Users tab.
	 * Connection IDs are chunked to keep the generated IN clauses bounded.
	 */
	private function getAnonymousIdentityErrorSummary(array $connection_ids, array &$user_counts): array
	{
		$summaries = [];
		foreach(array_chunk($connection_ids, 500) as $connection_id_chunk){
			$rows = $this->sql->select([
				"table" => "error_log",
				"columns" => [
					"title",
					"rel_table",
					"action",
					"created_by",
					"Errors" => ["count", "error_log_id"],
					"FirstSeen" => ["min", "created"],
					"LastSeen" => ["max", "created"],
				],
				"where" => [["connection_id", "IN", $connection_id_chunk]],
			]) ?: [];
			if($rows && !str::isNumericArray($rows)){
				$rows = [$rows];
			}

			foreach($rows as $row){
				$errors = (int)$row['Errors'];
				if($row['created_by'] ?? NULL){
					$user_id = $row['created_by'];
					$user_counts[$user_id] = ($user_counts[$user_id] ?? 0) + $errors;
				}
				$key = md5((string)$row['title'] . "\0" . (string)$row['rel_table'] . "\0" . (string)$row['action']);
				if(!isset($summaries[$key])){
					$summaries[$key] = [
						"title" => $row['title'] ?? NULL,
						"rel_table" => $row['rel_table'] ?? NULL,
						"action" => $row['action'] ?? NULL,
						"Errors" => 0,
						"FirstSeen" => $row['FirstSeen'] ?? NULL,
						"LastSeen" => $row['LastSeen'] ?? NULL,
					];
				}
				$summaries[$key]['Errors'] += $errors;
				if(!$summaries[$key]['FirstSeen'] || ($row['FirstSeen'] && $row['FirstSeen'] < $summaries[$key]['FirstSeen'])){
					$summaries[$key]['FirstSeen'] = $row['FirstSeen'];
				}
				if(!$summaries[$key]['LastSeen'] || ($row['LastSeen'] && $row['LastSeen'] > $summaries[$key]['LastSeen'])){
					$summaries[$key]['LastSeen'] = $row['LastSeen'];
				}
			}
		}

		$summaries = array_values($summaries);
		usort($summaries, static fn(array $a, array $b): int => $b['Errors'] <=> $a['Errors']);

		return $summaries;
	}

	private function getAnonymousIdentityUsers(array $user_ids, array $connection_counts, array $error_counts): array
	{
		if(!$user_ids){
			return [];
		}

		$users = $this->sql->select([
			"table" => "user",
			"columns" => ["user_id", "first_name", "last_name", "email"],
			"where" => [["user_id", "IN", $user_ids]],
			"include_removed" => true,
		]) ?: [];
		if($users && !str::isNumericArray($users)){
			$users = [$users];
		}
		$users_by_id = array_column($users, NULL, "user_id");

		$results = [];
		foreach($user_ids as $user_id){
			$user = $users_by_id[$user_id] ?? ["user_id" => $user_id];
			$user['connection_count'] = (int)($connection_counts[$user_id] ?? 0);
			$user['error_count'] = (int)($error_counts[$user_id] ?? 0);
			$results[] = $user;
		}
		usort($results, static function(array $a, array $b): int{
			$a_name = trim(($a['first_name'] ?? "") . " " . ($a['last_name'] ?? ""));
			$b_name = trim(($b['first_name'] ?? "") . " " . ($b['last_name'] ?? ""));
			return strcasecmp($a_name ?: (string)$a['user_id'], $b_name ?: (string)$b['user_id']);
		});

		return $results;
	}

	private function getErrorsRequest(array $vars): array
	{
		$order_by_col = in_array($vars['order_by_col'] ?? NULL, [
			"created",
			"title",
			"rel_table",
			"user.first_name",
		], true) ? $vars['order_by_col'] : NULL;

		return [
			"id" => (string)($vars['id'] ?? ""),
			"start" => max(0, (int)($vars['start'] ?? 0)),
			"length" => max(1, min(self::MAX_PAGE_LENGTH, (int)($vars['length'] ?? self::DEFAULT_PAGE_LENGTH))),
			"cursor" => is_string($vars['cursor'] ?? NULL) ? $vars['cursor'] : NULL,
			"order_by_col" => $order_by_col,
			"order_by_dir" => strtoupper($vars['order_by_dir'] ?? "ASC") == "DESC" ? "DESC" : "ASC",
		];
	}

	private function getErrorsWhere(array $vars): array
	{
		$where = [];
		switch($vars['resolved'] ?? NULL) {
		case "unresolved":
			$where[] = ["resolved", "IS", NULL];
			break;
		case "resolved":
			$where[] = ["resolved", "IS NOT", NULL];
			break;
		}

		foreach(self::FILTER_COLUMNS as $column){
			if(!array_key_exists($column, $vars)){
				continue;
			}
			$where[$column] = $vars[$column];
		}

		foreach(self::ANONYMOUS_FILTER_COLUMNS as $filter_column){
			if(!array_key_exists($filter_column, $vars)){
				continue;
			}
			$connection_ids = $this->getConnectionIdsByAnonymousFilter($filter_column, $vars[$filter_column]);
			# An impossible sentinel keeps an unmatched identity from broadening the result.
			$where[] = ["connection_id", "IN", $connection_ids ?: ["__no_matching_connection__"]];
			break;
		}

		return $where;
	}

	private function getConnectionIdsByAnonymousFilter(string $filter_column, $value): array
	{
		$connection_column = $filter_column == "anonymous_fingerprint" ? "fingerprint" : "ip";
		$connection_ids = [];
		foreach(["app", "log"] as $db){
			$connections = $this->sql->select([
				"db" => $db,
				"table" => "connection",
				"columns" => ["connection_id"],
				"where" => [$connection_column => $value],
				"include_meta" => true,
			]) ?: [];
			if($connections && !str::isNumericArray($connections)){
				$connections = [$connections];
			}
			foreach($connections as $connection){
				if($connection['connection_id'] ?? NULL){
					$connection_ids[] = $connection['connection_id'];
				}
			}
		}

		return array_values(array_unique($connection_ids));
	}

	private function getErrorsOrderBy(array $request): array
	{
		if(!$request['order_by_col']){
			return ["error_log_id" => "DESC"];
		}

		if($request['order_by_col'] == "user.first_name"){
			return [
				"`user`.`first_name` {$request['order_by_dir']}",
				"`error_log`.`error_log_id` DESC",
			];
		}

		return [
			$request['order_by_col'] => $request['order_by_dir'],
			"error_log_id" => "DESC",
		];
	}

	private function addUsersToErrors(array &$errors): void
	{
		$user_ids = array_values(array_unique(array_filter(array_column($errors, "created_by"))));
		$users_by_id = [];
		if($user_ids){
			$users = $this->sql->select([
				"table" => "user",
				"columns" => ["user_id", "first_name", "last_name"],
				"where" => [["user_id", "IN", $user_ids]],
			]) ?: [];
			foreach($users as $user){
				$users_by_id[$user['user_id']] = $user;
			}
		}

		foreach($errors as &$error){
			$user = $users_by_id[$error['created_by']] ?? NULL;
			$error['user'] = $user ? [$user] : [];
		}
		unset($error);
	}

	private function addConnectionsToErrors(array &$errors): void
	{
		$connection_ids = [];
		foreach($errors as $error){
			if(empty($error['created_by']) && !empty($error['connection_id'])){
				$connection_ids[] = $error['connection_id'];
			}
		}
		$connections_by_id = $this->getConnectionsById($connection_ids);

		foreach($errors as &$error){
			$error['connection'] = $connections_by_id[$error['connection_id'] ?? NULL] ?? NULL;
		}
		unset($error);
	}

	private function sendEmptyErrorsResponse(string $id): bool
	{
		$this->output->function("onDemandResponse", [
			"id" => $id,
			"start" => 1,
			"total_results" => 0,
			"row_count" => 0,
			"rows" => "<i>No rows found</i>",
		]);

		return true;
	}

	private function sendExhaustedErrorsResponse(array $request): bool
	{
		$this->output->function("onDemandResponse", [
			"id" => $request['id'],
			"start" => $request['start'],
			"total_results" => $request['start'],
			"row_count" => 0,
			"rows" => "",
		]);

		return true;
	}

	/**
	 * @param $error
	 *
	 * @return mixed
	 * @throws \Exception
	 */
	public function rowHandler(array $error, ?array $a = []): array
	{
		$row["Date"] = [
			"html" => str::ago($error['created']),
			"class" => "text-flat",
			"sm" => 1,
			//			"header_style" => [
			//				"min-width" => "100px",
			//			],
			//			"style" => [
			//				"min-width" => "100px",
			//			],
			"col_name" => "created",
		];

		$first_line = str::explode(["\r\n", "\n"], $error['message'])[0];
		$first_line = strip_tags($first_line);
		$header = "<b>{$error['title']}</b> " . $first_line;

		$body = html_entity_decode(trim($error['message']));
		$message_len = (int)($error['message_length'] ?? strlen($body));
		if($message_len > self::MAX_ERROR_BODY_LENGTH){
			$body = substr($body, 0, self::MAX_ERROR_BODY_LENGTH);
			$body = str::pre($body)
				. "<small class=\"text-muted\">(Truncated. Stored message is " . str::number($message_len) . " bytes.)</small>"
				. Button::generate([
					"title" => "View full message",
					"icon" => "expand",
					"size" => "s",
					"basic" => true,
					"hash" => [
						"rel_table" => "error_log",
						"rel_id" => $error['error_log_id'],
						"action" => "message",
					],
				]);
		}
		else {
			$body = str::pre($body);
		}

		$row["Type"] = [
			"accordion" => [
				"header" => [
					"class" => "text-flat",
					"title" => $header,
				],
				"body" => $body,
			],
			"sm" => 4,
			//			"class" => "text-flat",
			"col_name" => "title",
		];

		$hash = str::generate_uri([
			"rel_table" => $error['rel_table'],
			"rel_id" => $error['rel_id'],
			"action" => $error['action'],
		]);

		$error['vars'] = json_decode($error['vars'], true);

		if($error['vars']){
			$row['Action'] = [
				"accordion" => [
					"header" => $hash ?: "<span class=\"text-silent\">(None)</span>",
					"body" => str::pre(json_encode($error['vars'], JSON_PRETTY_PRINT)),
				],
			];
		}
		else {
			$row['Action'] = [
				"html" => $hash,
			];
		}
		$row['Action']['col_name'] = "rel_table";
		$row['Action']['class'] = "text-flat";
		//		$row['Action']['sm'] = 3;

		str::addNames($error['user']);
		$button_id = str::id("buttons");
		$user = $error['user'][0] ?? NULL;
		if($user){
			$user_label = $user['full_name'] ?: ("User " . substr($user['user_id'], 0, 8));
			$user_hash = [
				"rel_table" => "user",
				"rel_id" => $user['user_id'],
			];
		}
		else {
			$anonymous_identity = $this->getPreferredAnonymousIdentity(
				$error['connection'] ?? NULL,
				$error['connection_id'] ?? NULL
			);
			$user_label = $anonymous_identity['label'];
			if($anonymous_identity['value'] !== NULL && $anonymous_identity['value'] !== ""){
				$user_hash = [
					"rel_table" => "error_log",
					"action" => "anonymousIdentity",
					"vars" => [
						"identity_type" => $anonymous_identity['filter'],
						"identity_value" => rawurlencode((string)$anonymous_identity['value']),
					],
				];
			}
			else {
				$user_hash = [
					"rel_table" => "error_log",
					"action" => $error['resolved'] ? "resolved" : "unresolved",
					"vars" => [
						"created_by" => "NULL",
						$anonymous_identity['filter'] => "NULL",
					],
				];
			}
		}
		$row['User'] = [
			"sm" => 1,
			//			"header_style" => [
			//				"min-width" => "100px",
			//			],
			//			"style" => [
			//				"min-width" => "100px",
			//			],
			"class" => "text-flat",
			"col_name" => "user.first_name",
			"html" => htmlspecialchars($user_label, ENT_QUOTES, "UTF-8"),
			"hash" => $user_hash,
		];

		$row['Actions'] = [
			"sortable" => false,
			"sm" => "auto",
			"header_style" => [
				"min-width" => "180px",
			],
			"style" => [
				"min-width" => "180px",
			],
			"id" => $button_id,
			"button" => ErrorLog::getErrorButtons($error, $button_id),
		];

		return $row;
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function update($a): bool
	{
		# Replace "NULL" with NULL values
		if($a['vars']){
			foreach($a['vars'] as $key => $val){
				if($val == "NULL"){
					$a['vars'][$key] = NULL;
				}
			}
		}

		extract($a);

		if(!$this->user->is("admin")){
			//Only admins have access
			return $this->accessDenied();
		}

		$this->sql->update([
			"table" => $rel_table,
			"set" => $vars,
			"id" => $rel_id,
		]);

		$error = $this->sql->select([
			"table" => $rel_table,
			"id" => $rel_id,
		]);

		$this->output->update("#{$vars['button_id']}", Button::get([
			"button" => ErrorLog::getErrorButtons($error, $vars['button_id']),
		]));

		$this->log->success([
			"icon" => Icon::get("error"),
			"title" => "Error updated",
			"message" => "The error was updated.",
		]);

		# Closes the (top-most) modal
		$this->output->closeModal();

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function resolveAll($a)
	{
		extract($a);

		if(!$this->user->is("admin")){
			//Only admins have access
			return $this->accessDenied();
		}

		if($vars){
			foreach($vars as $key => $val){
				if($val == "NULL"){
					$vars[$key] = NULL;
					continue;
				}
				$vars[$key] = urldecode($val);
			}
		}

		$result = $this->sql->update([
			"table" => $rel_table,
			"set" => [
				"resolved" => "NOW()",
			],
			"where" => array_merge($vars ?: [], [
				"resolved" => NULL,
			]),
		]);

		$this->log->success([
			"icon" => Icon::get("resolve"),
			"title" => str::pluralise_if($result['affected_rows'], "error", true) . " resolved",
			"message" => str::were($result['affected_rows'], "error", true) . " marked as resolved.",
		]);

		$this->hash->set([
			"rel_table" => $rel_table,
			"action" => "unresolved",
		]);

		return true;
	}

	/**
	 * Generates buttons for a given error.
	 *
	 * @param array  $error
	 * @param string $button_id
	 *
	 * @return array
	 */
	public static function getErrorButtons(array $error, string $button_id): array
	{
		if($error['resolved']){
			//if this error has been resolved
			$buttons[] = [
				"colour" => "primary",
				"basic" => true,
				"disabled" => true,
				"size" => "s",
				"icon" => "play",
			];

			$buttons[] = [
				"size" => "s",
				"alt" => "Mark error as unresolved again",
				"icon" => "flag-alt",
				"basic" => true,
				"colour" => "success",
				"class" => "resolved float-right",
				"hash" => [
					"rel_table" => "error_log",
					"rel_id" => $error['error_log_id'],
					"action" => "update",
					"vars" => [
						"button_id" => $button_id,
						"resolved" => "NULL",
						"silent" => true,
					],
				],
			];
		}
		else {
			//If the error is unresolved
			$buttons[] = [
				"colour" => "primary",
				"size" => "s",
				"alt" => "Execute the request that caused the error",
				"hash" => $error,
				"icon" => "play",
			];

			$buttons[] = [
				"basic" => true,
				"size" => "s",
				"alt" => "Mark error as resolved",
				"icon" => "flag-checkered",
				"colour" => "success",
				"class" => "unresolved",
				"hash" => [
					"rel_table" => "error_log",
					"rel_id" => $error['error_log_id'],
					"action" => "update",
					"vars" => [
						"button_id" => $button_id,
						"resolved" => "NOW()",
						"silent" => true,
					],
				],
			];
		}

		if($error['issue_tracker_id']){
			$buttons[] = [
				"basic" => true,
				"size" => "s",
				"alt" => "Unlink or link to different existing issue",
				"hash" => [
					"rel_table" => "error_log",
					"rel_id" => $error['error_log_id'],
					"action" => "link_to_existing_issue",
					"vars" => [
						"button_id" => $button_id,
					],
				],
				"icon" => "unlink",
				"colour" => "info",
			];
		}
		else {
			$buttons[] = [
				"basic" => true,
				"size" => "s",
				"alt" => "Create an issue from this error",
				"hash" => [
					"rel_table" => "issue_tracker",
					"action" => "new",
					"vars" => [
						"button_id" => $button_id,
						"error_log_id" => $error['error_log_id'],
						"issue_type_id" => "908b20bb-ed0e-405e-858a-83682ba4533c", //bug
					],
				],
				"icon" => "bug",
				"colour" => "warning",
			];

			$buttons[] = [
				"basic" => true,
				"size" => "s",
				"alt" => "Add to existing issue",
				"hash" => [
					"rel_table" => "error_log",
					"rel_id" => $error['error_log_id'],
					"action" => "link_to_existing_issue",
					"vars" => [
						"button_id" => $button_id,
					],
				],
				"icon" => "link",
				"colour" => "info",
			];
		}

		return $buttons;
	}
}
