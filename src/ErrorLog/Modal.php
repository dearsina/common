<?php


namespace App\Common\ErrorLog;


use App\Common\str;
use App\UI\Form\Form;
use App\UI\Grid;
use App\UI\Icon;
use App\UI\Table;

/**
 * Class Modal
 * @package App\Common\ErrorLog
 */
class Modal extends \App\Common\Prototype {
	public function anonymousIdentity(string $identity_type, string $identity_value, array $connections, array $users, array $errors, array $ip_details = []): string
	{
		$label = $this->anonymousIdentityLabel($identity_type, $identity_value);
		$tabs = [$this->anonymousAssociationsTab($identity_type, $connections, $users)];
		if($identity_type == "anonymous_ip"){
			$tabs[] = $this->anonymousIpDetailsTab($identity_value, $ip_details);
		}
		$tabs = array_merge($tabs, [
			$this->anonymousUsersTab($users),
			$this->anonymousErrorsTab($identity_type, $identity_value, $errors),
		]);

		$modal = new \App\UI\Modal\Modal([
			"size" => "xl",
			"class" => "modal-tab",
			"icon" => Icon::get("error"),
			"header" => "Anonymous identity: " . htmlspecialchars($label, ENT_QUOTES, "UTF-8"),
			"tabs" => ["tabs" => $tabs],
			"footer" => ["button" => ["close_md"]],
			"dismissible" => true,
			"draggable" => true,
			"resizable" => true,
		]);

		return $modal->getHTML();
	}

	private function anonymousIpDetailsTab(string $ip, array $ip_details): array
	{
		$record = reset($ip_details) ?: [];
		if(!$record){
			$html = $this->anonymousEmpty("No stored geolocation details were found for this IP address.");
		}
		else {
			$record['ip'] = $record['ip'] ?? $ip;
			$preferred_order = [
				"ip", "type", "city", "region_name", "region", "country_name", "country_code",
				"continent_name", "continent_code", "zip", "postal", "latitude", "longitude",
				"time_zone", "timezone", "calling_code", "asn", "organisation", "organization",
				"carrier", "created", "updated",
			];
			$ordered = [];
			foreach($preferred_order as $key){
				if(array_key_exists($key, $record)){
					$ordered[$key] = $record[$key];
					unset($record[$key]);
				}
			}
			$ordered = array_merge($ordered, $record);
			$rows = [];
			foreach($ordered as $key => $value){
				if($value === NULL || $value === "" || $key == "removed_by"){
					continue;
				}
				$rows[] = [
					"Detail" => htmlspecialchars($this->anonymousDetailLabel((string)$key), ENT_QUOTES, "UTF-8"),
					"Value" => $this->anonymousIpDetailValue((string)$key, $value),
				];
			}
			$latitude = $ordered['latitude'] ?? NULL;
			$longitude = $ordered['longitude'] ?? NULL;
			if($latitude !== NULL && $longitude !== NULL){
				$map_url = "https://www.google.com/maps/@" . rawurlencode((string)$latitude)
					. "," . rawurlencode((string)$longitude) . ",8z";
				$rows[] = [
					"Detail" => "Map",
					"Value" => '<a href="' . htmlspecialchars($map_url, ENT_QUOTES, "UTF-8") . '" target="_blank" rel="noopener">View map</a>',
				];
			}
			if(count($ip_details) > 1){
				$rows[] = [
					"Detail" => "Stored records",
					"Value" => str::number(count($ip_details), NULL, NULL, 0),
				];
			}
			$html = Table::generate($rows);
		}

		return [
			"id" => "anonymous-identity-ip-details",
			"header" => "IP details",
			"icon" => ["name" => "location-dot", "type" => "light"],
			"body" => ["html" => $html],
		];
	}

	private function anonymousIpDetailValue(string $key, $value): string
	{
		$decoded = NULL;
		$is_object = false;
		if($this->decodeAnonymousJson($value, $decoded, $is_object)){
			return $is_object
				? $this->anonymousJsonObject($decoded)
				: $this->anonymousJsonList($decoded);
		}
		if(is_bool($value)){
			return $value ? "Yes" : "No";
		}
		if(in_array($key, ["created", "updated", "removed"], true)){
			return $this->anonymousDate($value);
		}
		$value = htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
		if(in_array($key, ["ip", "latitude", "longitude", "asn", "route"], true)){
			return str::monospace($value);
		}

		return $value;
	}

	private function decodeAnonymousJson($value, &$decoded, bool &$is_object): bool
	{
		if(is_object($value)){
			$decoded = (array)$value;
			$is_object = true;
			return true;
		}
		if(is_array($value)){
			$decoded = $value;
			$is_object = !array_is_list($value);
			return true;
		}
		if(!is_string($value)){
			return false;
		}

		$json = trim($value);
		if(!$json || !in_array($json[0], ["[", "{"], true)){
			return false;
		}
		try {
			$json_value = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
		}
		catch(\JsonException $e){
			return false;
		}
		if(is_object($json_value)){
			$decoded = (array)$json_value;
			$is_object = true;
			return true;
		}
		if(!is_array($json_value)){
			return false;
		}
		$decoded = $json_value;
		$is_object = false;

		return true;
	}

	/** Render a JSON object as compact key/value rows. */
	private function anonymousJsonObject(array $object): string
	{
		if(!$object){
			return '<span class="text-silent text-italic">(Empty object)</span>';
		}

		$rows = [];
		foreach($object as $key => $value){
			$rows[$this->anonymousDetailLabel((string)$key)] = $this->anonymousJsonNestedValue((string)$key, $value);
		}

		return '<div class="small">' . Grid::generateRows([
			"rows" => $rows,
			"breakpoint" => false,
			"split" => false,
		]) . '</div>';
	}

	/** Render a JSON list as a small table, using object keys as columns where possible. */
	private function anonymousJsonList(array $list): string
	{
		if(!$list){
			return '<span class="text-silent text-italic">(Empty list)</span>';
		}

		$normalised = [];
		$columns = [];
		foreach($list as $item){
			if(is_object($item)){
				$item = (array)$item;
			}
			if(!is_array($item)){
				$item = ["value" => $item];
			}
			$normalised[] = $item;
			foreach(array_keys($item) as $column){
				$columns[(string)$column] = true;
			}
		}

		$rows = [];
		foreach($normalised as $item){
			$row = [];
			foreach(array_keys($columns) as $column){
				$row[$this->anonymousDetailLabel($column)] = array_key_exists($column, $item)
					? $this->anonymousJsonNestedValue($column, $item[$column])
					: "-";
			}
			$rows[] = $row;
		}

		return '<div class="small">' . Table::generate($rows, [
			"class" => ["table-sm"],
			"sortable" => false,
		]) . '</div>';
	}

	private function anonymousJsonNestedValue(string $key, $value): string
	{
		$decoded = NULL;
		$is_object = false;
		if($this->decodeAnonymousJson($value, $decoded, $is_object)){
			return $is_object
				? $this->anonymousJsonObject($decoded)
				: $this->anonymousJsonList($decoded);
		}
		if($value === NULL || $value === ""){
			return "-";
		}
		if(is_bool($value)){
			return $value ? "Yes" : "No";
		}
		$value = htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
		if(in_array($key, ["ip", "latitude", "longitude", "asn", "route"], true)){
			return str::monospace($value);
		}

		return $value;
	}

	/** Use one label formatter for the main details and all nested JSON tables. */
	private function anonymousDetailLabel(string $key): string
	{
		$label = str::title($key);
		$acronyms = [
			"Ip" => "IP",
			"Id" => "ID",
			"Asn" => "ASN",
			"Isp" => "ISP",
			"Mcc" => "MCC",
			"Mnc" => "MNC",
			"Eu" => "EU",
			"Url" => "URL",
			"Utc" => "UTC",
		];

		return preg_replace_callback('/\b(' . implode('|', array_keys($acronyms)) . ')\b/',
			static fn(array $match): string => $acronyms[$match[1]],
			$label
		);
	}

	private function anonymousAssociationsTab(string $identity_type, array $connections, array $users): array
	{
		if($identity_type == "connection_id"){
			return [
				"id" => "anonymous-identity-connections",
				"header" => "Connection details",
				"icon" => ["name" => "link", "type" => "light"],
				"body" => ["html" => $this->anonymousConnectionTable($connections, $users)],
			];
		}

		$is_ip = $identity_type == "anonymous_ip";
		$related_column = $is_ip ? "fingerprint" : "ip";
		$related_type = $is_ip ? "anonymous_fingerprint" : "anonymous_ip";
		$related_title = $is_ip ? "Fingerprint" : "IP address";
		$groups = [];
		foreach($connections as $connection){
			$value = $connection[$related_column] ?? NULL;
			if($value === NULL || $value === ""){
				continue;
			}
			$key = (string)$value;
			if(!isset($groups[$key])){
				$groups[$key] = [
					"connections" => 0,
					"users" => [],
					"first_seen" => NULL,
					"last_seen" => NULL,
				];
			}
			$groups[$key]['connections']++;
			if($connection['user_id'] ?? NULL){
				$groups[$key]['users'][$connection['user_id']] = true;
			}
			$seen = $connection['created'] ?? $connection['opened'] ?? NULL;
			if($seen && (!$groups[$key]['first_seen'] || $seen < $groups[$key]['first_seen'])){
				$groups[$key]['first_seen'] = $seen;
			}
			if($seen && (!$groups[$key]['last_seen'] || $seen > $groups[$key]['last_seen'])){
				$groups[$key]['last_seen'] = $seen;
			}
		}

		$rows = [];
		foreach($groups as $value => $group){
			$rows[] = [
				$related_title => [
					"html" => str::monospace(htmlspecialchars($value, ENT_QUOTES, "UTF-8")),
					"hash" => $this->anonymousIdentityHash($related_type, $value),
				],
				"Connections" => str::number($group['connections'], NULL, NULL, 0),
				"Users" => str::number(count($group['users']), NULL, NULL, 0),
				"First seen" => $this->anonymousDate($group['first_seen']),
				"Last seen" => $this->anonymousDate($group['last_seen']),
			];
		}
		usort($rows, static function(array $a, array $b) use ($related_title): int{
			return strcasecmp(strip_tags((string)$a[$related_title]['html']), strip_tags((string)$b[$related_title]['html']));
		});

		return [
			"id" => "anonymous-identity-associations",
			"header" => $is_ip ? "Fingerprints" : "IP addresses",
			"icon" => ["name" => $is_ip ? "fingerprint" : "location-dot", "type" => "light"],
			"body" => [
				"html" => $rows
					? Table::generate($rows)
					: $this->anonymousEmpty("No associated " . ($is_ip ? "fingerprints" : "IP addresses") . " were recorded."),
			],
		];
	}

	private function anonymousConnectionTable(array $connections, array $users): string
	{
		if(!$connections){
			return $this->anonymousEmpty("No connection record was found. Errors may remain after connection history has been archived or removed.");
		}

		$users_by_id = array_column($users, NULL, "user_id");
		$rows = [];
		foreach($connections as $connection){
			$user_id = $connection['user_id'] ?? NULL;
			$user = $users_by_id[$user_id] ?? NULL;
			$user_name = trim(($user['first_name'] ?? "") . " " . ($user['last_name'] ?? ""));
			$rows[] = [
				"Connection" => str::monospace(htmlspecialchars((string)$connection['connection_id'], ENT_QUOTES, "UTF-8")),
				"IP address" => $this->anonymousIdentityCell("anonymous_ip", $connection['ip'] ?? NULL),
				"Fingerprint" => $this->anonymousIdentityCell("anonymous_fingerprint", $connection['fingerprint'] ?? NULL),
				"User" => $user_id ? [
					"html" => htmlspecialchars($user_name ?: ($user['email'] ?? $user_id), ENT_QUOTES, "UTF-8"),
					"hash" => ["rel_table" => "user", "rel_id" => $user_id, "action" => "edit"],
				] : "-",
				"Session" => str::monospace(htmlspecialchars((string)($connection['session_id'] ?? "-"), ENT_QUOTES, "UTF-8")),
				"Opened" => $this->anonymousDate($connection['opened'] ?? $connection['created'] ?? NULL),
				"Closed" => $this->anonymousDate($connection['closed'] ?? NULL),
				"Source" => htmlspecialchars((string)($connection['_storage'] ?? "-"), ENT_QUOTES, "UTF-8"),
			];
		}

		return Table::generate($rows);
	}

	private function anonymousUsersTab(array $users): array
	{
		$rows = [];
		foreach($users as $user){
			$user_id = $user['user_id'];
			$name = trim(($user['first_name'] ?? "") . " " . ($user['last_name'] ?? ""));
			$rows[] = [
				"User" => [
					"html" => htmlspecialchars($name ?: "User " . substr($user_id, 0, 8), ENT_QUOTES, "UTF-8"),
					"hash" => ["rel_table" => "user", "rel_id" => $user_id, "action" => "edit"],
				],
				"Email" => htmlspecialchars((string)($user['email'] ?? "-"), ENT_QUOTES, "UTF-8"),
				"User ID" => str::monospace(htmlspecialchars($user_id, ENT_QUOTES, "UTF-8")),
				"Connections" => str::number((int)$user['connection_count'], NULL, NULL, 0),
				"Errors" => str::number((int)$user['error_count'], NULL, NULL, 0),
			];
		}

		return [
			"id" => "anonymous-identity-users",
			"header" => "Users",
			"icon" => ["name" => "users", "type" => "light"],
			"body" => [
				"html" => $rows
					? Table::generate($rows)
					: $this->anonymousEmpty("This identity has not been associated with a known user."),
			],
		];
	}

	private function anonymousErrorsTab(string $identity_type, string $identity_value, array $errors): array
	{
		$rows = [];
		foreach($errors as $error){
			$base_vars = [$identity_type => rawurlencode($identity_value)];
			$type_vars = array_merge($base_vars, ["title" => $error['title'] === NULL ? "NULL" : rawurlencode((string)$error['title'])]);
			$route_vars = array_merge($base_vars, [
				"rel_table" => $error['rel_table'] === NULL ? "NULL" : rawurlencode((string)$error['rel_table']),
				"action" => $error['action'] === NULL ? "NULL" : rawurlencode((string)$error['action']),
			]);
			$all_vars = array_merge($type_vars, $route_vars);
			$route = trim((string)$error['rel_table'] . "/" . (string)$error['action'], "/") ?: "(None)";
			$rows[] = [
				"Error" => [
					"html" => htmlspecialchars((string)($error['title'] ?: "(None)"), ENT_QUOTES, "UTF-8"),
					"hash" => ["rel_table" => "error_log", "action" => "all", "vars" => $type_vars],
				],
				"Route" => [
					"html" => str::monospace(htmlspecialchars($route, ENT_QUOTES, "UTF-8")),
					"hash" => ["rel_table" => "error_log", "action" => "all", "vars" => $route_vars],
				],
				"Errors" => [
					"html" => str::number((int)$error['Errors'], NULL, NULL, 0),
					"hash" => ["rel_table" => "error_log", "action" => "all", "vars" => $all_vars],
				],
				"First seen" => $this->anonymousDate($error['FirstSeen'] ?? NULL),
				"Last seen" => $this->anonymousDate($error['LastSeen'] ?? NULL),
			];
		}

		return [
			"id" => "anonymous-identity-errors",
			"header" => "Errors",
			"icon" => ["name" => "triangle-exclamation", "type" => "light"],
			"body" => [
				"html" => $rows
					? Table::generate($rows)
					: $this->anonymousEmpty("No errors are associated with this identity."),
			],
		];
	}

	private function anonymousIdentityCell(string $identity_type, $identity_value)
	{
		if($identity_value === NULL || $identity_value === ""){
			return "-";
		}

		return [
			"html" => str::monospace(htmlspecialchars((string)$identity_value, ENT_QUOTES, "UTF-8")),
			"hash" => $this->anonymousIdentityHash($identity_type, (string)$identity_value),
		];
	}

	private function anonymousIdentityHash(string $identity_type, string $identity_value): array
	{
		return [
			"rel_table" => "error_log",
			"action" => "anonymousIdentity",
			"vars" => [
				"identity_type" => $identity_type,
				"identity_value" => rawurlencode($identity_value),
			],
		];
	}

	private function anonymousIdentityLabel(string $identity_type, string $identity_value): string
	{
		$prefix = [
			"anonymous_fingerprint" => "FP",
			"anonymous_ip" => "IP",
			"connection_id" => "CO",
		][$identity_type] ?? "ID";

		return "{$prefix} {$identity_value}";
	}

	private function anonymousDate($date): string
	{
		return $date ? str::localDateTime((string)$date, "H:i:s, j M Y") : "-";
	}

	private function anonymousEmpty(string $message): string
	{
		return '<p class="text-silent text-italic">' . htmlspecialchars($message, ENT_QUOTES, "UTF-8") . '</p>';
	}

	public function message(array $error): string
	{
		$modal = new \App\UI\Modal\Modal([
			"size" => "xl",
			"icon" => Icon::get("error"),
			"header" => $error['title'] ?: "Error message",
			"body" => str::pre(html_entity_decode(trim((string)$error['message']))),
			"footer" => [
				"button" => ["close_md"],
			],
			"draggable" => true,
			"resizable" => true,
		]);

		return $modal->getHTML();
	}

	/**
	 * @param $a
	 *
	 * @return string
	 */
	public function linkToExistingIssue($a){
		extract($a);

		$buttons[] = [
			"colour" => "primary",
			"icon" => "link",
			"title" => "Link",
			"type" => "submit"
		];

		if($vars['issue_tracker_id']){
			//if this error has already been linked
			$buttons[] = [
				"basic" => true,
				"colour" => "red",
				"icon" => "unlink",
				"alt" => "Remove the existing link between this error and an issue",
				"hash" => [
					"rel_table" => $rel_table,
					"rel_id" => $rel_id,
					"action" => "update",
					"vars" => [
						"issue_tracker_id" => NULL,
						"id" => $vars['button_id']
					]
				],
				"approve" => true
			];
		}

		$buttons[] = "cancel_md";

		$form = new Form([
			"action" => "update",
			"rel_table" => $rel_table,
			"rel_id" => $rel_id,
			"fields" => Field::existingIssues($vars),
			"buttons" => $buttons,
			"modal" => true
		]);

		$modal = new \App\UI\Modal\Modal([
			"size" => "xl",
			"icon" => Icon::get("link"),
			"header" => "Link to existing issue",
			"body" => $form->getHTML(),
			"approve" => "change",
			"draggable" => true,
			"resizable" => true
		]);

		return $modal->getHTML();
	}
}
