<?php


namespace App\Common;

use App\Common\ConnectionMessage\ConnectionMessage;
use App\Common\SQL\Factory;
use App\Common\SQL\Info\Info;
use App\Common\SQL\mySQL\mySQL;
use App\Common\WebSocketServer\InternalPushProtocol;

/**
 * Class PA
 * @package App\Common
 */
class PA {
	/**
	 * @var log
	 */
	private $log;

	/**
	 * @var mySQL
	 */
	private $sql;

	/**
	 * @var Info
	 */
	private $info;

	/**
	 * Both join and where are used to build
	 * a query to identify potential recipients
	 * of immediate alerts.
	 *
	 * @var array
	 */
	private array $join = [];
	private array $where = [];

	private static $instance = NULL;
	private static bool $tcp_fallback_reported = false;

	/**
	 * The constructor is private so that the class can be run in static mode
	 *
	 */
	private function __construct()
	{
		# Set up an internal alert
		$this->log = Log::getInstance();
		$this->sql = Factory::getInstance();
	}

	/**
	 * Shortcut for complex, repeated SQL queries. Simple syntax:
	 * <code>
	 * $rel = $this->info($rel_table, $rel_id, $refresh);
	 * </code>
	 * alternatively, add more colour:
	 * <code>
	 * $rel = $this->info([
	 *    "rel_table" => $rel_table,
	 *    "rel_id" => $rel_id,
	 *    "where" => [
	 *        "key" => "val"
	 *    ]
	 * ], NULL, $refresh, ["joins"]);
	 * </code>
	 *
	 * @param             $rel_table_or_array
	 * @param string|null $rel_id
	 * @param null        $refresh
	 * @param array|null  $joins
	 *
	 * @return array|null
	 * @throws Exception
	 */
	protected function info($rel_table_or_array, ?string $rel_id = NULL, $refresh = NULL, ?array $joins = NULL): ?array
	{
		if(!$this->info){
			$this->info = Info::getInstance();
		}
		return $this->info->getInfo($rel_table_or_array, $rel_id, (bool)$refresh, $joins);
	}

	/**
	 * Stopps cloning of the object
	 */
	private function __clone()
	{
	}

	/**
	 * Stops unserializing of the object
	 */
	public function __wakeup()
	{
	}

	/**
	 * Is the instance to call to initiate the
	 * connection to the Websocket server.
	 * <code>
	 * $this->pa = PA::getInstance();
	 * </code>
	 * @return PA
	 */
	public static function getInstance()
	{
		# Check if instance is already exists
		if(self::$instance == NULL){
			self::$instance = new PA();
		}
		return self::$instance;
	}

	/**
	 * Sends data to the requested list of recipients.
	 * If the recipient doesn't have a WebSockets recipient
	 * address (an FD number), the data is stored awaiting
	 * a pull request from the recipient's browser.
	 *
	 * @param array $recipients
	 * @param array $data
	 *
	 * @return bool
	 */
	public function speak(array $recipients, array $data): bool
	{
		if($connections = $this->getConnections($recipients)){
			# For each connection found, determine whether it's a push or a pull connection
			foreach($connections as $connection){
				# Push (WebSockets)
				if($connection['fd']){
					//If a connection has an FD (WebSocket recipient address)

					# Add them to the list of recipients for the push message
					$fds[] = $connection['fd'];
				}

				# Pull (Data is stored, awaiting pull from browser)
				else if ($connection['connection_id']){

					# Store the data for pull request downloads
					ConnectionMessage::store($connection['connection_id'], $data);
				}
			}
		}

		if(!$fds){
			//if no currently open connections fit the criteria
			return false;
			//Don't push any messages on the network
		}

		try {
			$this->push($fds, $data);
		}
		catch(\Exception $e) {
			$this->log->error([
				"title" => "Immediate alert failed",
				"message" => $e->getMessage(),
				"trace" => $e->getTraceAsString(),
			]);
			return false;
		}

		return true;
	}

	/**
	 * Sends a message to the _current_ user (only).
	 *
	 * Useful if messages are to be funnelled back
	 * mid-process.
	 *
	 * @param array $output The output from $this->output->get() or other array of messages to send to the user.
	 */
	public function asyncSpeak(array $output): void
	{
		# See if there is global data about the requester
		global $user_id;
		global $session_id;
		global $connection_id;

		# Ensure there is a recipient
		if($connection_id){
			$recipients['connection_id'] = $connection_id;
		}

		if($session_id){
			$recipients['session_id'] = $session_id;
		}

		else if($user_id){
			$recipients['user_id'] = $user_id;
		}

		else {
			return;
		}
		/**
		 * Session ID takes precedence over user ID because
		 * in the event that both are passed, the
		 * session ID is a more reliable way to identify
		 * the user, especially during the login process.
		 */

		# Force to true
		$output['success'] = true;
		/**
		 * The reason why success is forced to true,
		 * even if scenarios where it's not, is that
		 * any success=false that reaches JS, will
		 * automatically prompt the URL to silently
		 * be reverted one step. This could have
		 * unintended consequences.
		 *
		 * Asynchronous requests should not
		 * be able to dictate history steps because
		 * the request is not aware of where the user
		 * is at the time of output delivery.
		 *
		 * Asynchronous requests can, but only under
		 * careful considerations, force a hash change
		 * and direct the user to a particular page.
		 *
		 */

		# Send the output to their screen
		$this->speak($recipients, $output);
	}

	/**
	 * Given the array from speak,
	 * builds a list of recipient
	 * connection FDs.
	 * If no recipients are found,
	 * returns bool FALSE.
	 *
	 * @param array $a
	 *
	 * @return array|bool
	 */
	private function getConnections(array $a): ?array
	{
		# Failsafe in case someone sends an empty array (but with valid keys)
		foreach($a as $key => $val){
			if(!strlen($val)){
				unset($a[$key]);
			}
		}
		if(!$a){
			return NULL;
		}

		extract($a);

		# If a list of recipient FDs was explicitly sent
		if($a['fd']){
			return is_array($a['fd']) ? $a['fd'] : [$a['fd']];
		}

		# If a connection ID has been passed or can be inferred, use it to get the FD
		if($fd = $this->getConnectionFromId($a)){
			return [$fd];
		}

		# We're only interested in connections on the current server
		$server = $this->sql->select([
			"columns" => "server_id",
			"table" => "connection",
			"where" => [
				["server_id", "IS NOT", NULL],
			],
			"order_by" => [
				"connection_id" => "DESC",
			],
			"limit" => 1,
		]);
		$this->or["server_id"] = $server['server_id'];

		# We're only interested in currently open connections
		$this->where = [
			"closed" => NULL,
		];

		# Reset the join array
		$this->join = [];

		# User permissions based recipients
		$this->getRecipientsBasedOnUserPermissions($a);

		# Role-based recipients
		$this->getRecipientsBasedOnRolePermissions($a);

		# Requester based recipient (there is only one requester at any time)
		$this->getRecipientsBasedOnRequester($a);

		/**
		 * In cases where the registered user or client
		 * doesn't have WebSockets enabled, their connection
		 * row will not have a server ID or an FD number.
		 *
		 * If we're getting those connections, we must also
		 * include those rows where the server ID is null.
		 *
		 * However, this only applies to when we are looking
		 * for an explicit user or session.
		 */
		if($connection_id || $user_id || $session_id){
			# We're only interested in one connection
			$limit = 1;

			# And it should be with a server ID, the newest first
			$order_by = [
				"server_id" => "DESC",
				"connection_id" => "DESC",
			];

			$this->or[] = ["server_id", "IS", NULL];
		}

		else {
			/**
			 * If we're not looking for a particular user
			 * or session (non-registered user, like a client),
			 * we are only interested in WebSocket connections,
			 * those with FD numbers.
			 */
			$this->where[] = ["fd", "IS NOT", NULL];
		}

		if(!$connections = $this->sql->select([
			"table" => "connection",
			"join" => $this->join,
			"where" => $this->where,
			"or" => $this->or,
			"limit" => $limit,
			"order_by" => $order_by,
		])){
			return NULL;
		}

		# Always make sure the connections array is numerical
		if(!str::isNumericArray($connections)){
			$connections = [$connections];
		}

		return $connections;
	}

	private function getConnectionFromId(array $a): ?array
	{
		# The current user ID
		global $user_id;

		# The current session ID (unless one has been passed)
		global $session_id;
		$session_id = $session_id ?: session_id();

		# The current connection ID
		global $connection_id;

		# If an / another connection ID has already been passed, use it
		if($a['connection_id']){
			return $this->sql->select([
				# Keep the ID so speak() can queue messages when WebSockets are unavailable.
				"columns" => ["connection_id", "fd"],
				"table" => "connection",
				"id" => $a['connection_id'],
			]);
		}

		# If the connection has not been set, pencils down
		if(!$connection_id){
			return NULL;
		}

		# If the given user ID is our own user ID, use the connection ID instead to pinpoint the tab
		if($a['user_id'] && $user_id){
			if($a['user_id'] == $user_id){
				return $this->sql->select([
					"columns" => ["connection_id", "fd"],
					"table" => "connection",
					"id" => $connection_id,
				]);
			}
		}

		# If the given session ID is our own session ID, use the connection ID instead to pinpoint the tab
		if($a['session_id'] && $session_id){
			if($a['session_id'] == $session_id){
				return $this->sql->select([
					"columns" => ["connection_id", "fd"],
					"table" => "connection",
					"id" => $connection_id,
				]);
			}
		}

		return NULL;
	}

	/**
	 * If a `rel_table` is included, will send the message to any
	 * user who has permissions to READ that `rel_table`.
	 * If a `rel_id` is included, will limit it to those with
	 * permissions for the `rel_table` + `rel_id` *combined*.
	 *
	 * @param $a
	 */
	private function getRecipientsBasedOnUserPermissions($a): void
	{
		extract($a);

		if(!$rel_table){
			return;
		}

		$this->join[] = [
			"columns" => false,
			"table" => "user_permission",
			"on" => "user_id",
			"where" => [
				"rel_table" => $rel_table,
				"rel_id" => $rel_id ?: false,
				"r" => true,
				// The user needs to at least have read access
			],
		];
	}

	/**
	 * If a particular `role` is included, will send the message to
	 * any user who is currently logged in as that role.
	 *
	 * @param $a
	 */
	private function getRecipientsBasedOnRolePermissions($a): void
	{
		extract($a);

		if(!$role){
			return;
		}

		$this->join[] = [
			"columns" => false,
			"table" => "user_role",
			"on" => "user_id",
			"where" => [
				"rel_table" => $role,
			],
		];
	}

	/**
	 * Requester data can be sent as user_id and session_id variables.
	 *
	 * @param $a
	 */
	private function getRecipientsBasedOnRequester($a): void
	{
		extract($a);

		if($connection_id){
			$this->where['connection_id'] = $connection_id;
		}

		if($user_id){
			$this->where['user_id'] = $user_id;
		}

		if($session_id){
			$this->where['session_id'] = $session_id;
		}
	}

	/**
	 * Push a message to a given list of recipients.
	 *
	 * @param array $fd      A numerical array of recipients (`fd` numbers)
	 * @param array $message An array of messages, direction, instructions.
	 *
	 * @throws \Exception
	 */
	public function push(array $fd, array $message): void
	{
		if(empty($fd)){
			throw new \Exception("No recipients provided.");
		}
		if(empty($message)){
			throw new \Exception("No message provided.");
		}

		if(!$this->tcpPushEnabled()){
			$this->legacySwoolePush($fd, $message);
			return;
		}

		try {
			$this->tcpPush($fd, $message);
			return;
		}
		catch(\Throwable $tcp_error) {
			$this->reportTcpFallback($tcp_error);
		}

		try {
			$this->legacySwoolePush($fd, $message);
		}
		catch(\Throwable $legacy_error) {
			throw new \RuntimeException(
				"Internal TCP push failed ({$tcp_error->getMessage()}); legacy WebSocket fallback also failed ({$legacy_error->getMessage()}).",
				(int)$legacy_error->getCode(),
				$legacy_error
			);
		}
	}

	private function tcpPushEnabled(): bool
	{
		return filter_var($_ENV["websocket_internal_tcp_enabled"] ?? false, FILTER_VALIDATE_BOOL);
	}

	private function reportTcpFallback(\Throwable $throwable): void
	{
		if(self::$tcp_fallback_reported){
			return;
		}

		self::$tcp_fallback_reported = true;
		error_log("In-process HTTPS WebSocket push failed; using the legacy WebSocket transport. {$throwable->getMessage()}");
	}

	/**
	 * Sends a message to specified recipient connections using the Swoole HTTP client.
	 * If the message size exceeds a certain limit, the message is stored in a temporary file, and a link is sent instead.
	 *
	 * @param array $fd      An array of file descriptors representing the connections to which the message should be sent.
	 * @param array $message The content of the message to be pushed to the specified connections.
	 *
	 * @return void
	 *
	 * @throws \Exception If there is an error during the execution of the shell command.
	 */
	public function legacySwoolePush(array $fd, array $message): void
	{
		//		if(str::runFromCLI()){
		//			//If this method is called from the CLI
		//
		//			/**
		//			 * The below needs to be in the go() function because Swoole said so
		//			 * @link https://www.qinziheng.com/swoole/7477.htm
		//			 */
		//			go(function() use($fd, $message){
		//				$client = new Client($_ENV['websocket_internal_ip'], $_ENV['websocket_internal_port']);
		//				$client->upgrade("/");
		//				$client->push(json_encode([
		//					"fd" => $fd,
		//					"data" => $message
		//				]));
		//				$client->close();
		//			});
		//
		//			return;
		//		}

		/**
		 * For some reason, this doesn't work. So we're doing a hack-y version below,
		 * where data > 900 chars is stored in a file and the file link is sent instead.
		 * This is to avoid hitting shell_exec max string limits.
		 *
		 * StackOverflow ticket:
		 * @link https://stackoverflow.com/q/67708754/429071
		 */

		# Prepare the data as a single commandline friendly json string
		$data = urlencode(json_encode([
			"fd" => $fd,
			"data" => $message,
		]));

		# Place the whole thing in a co-routine
		$cmd = "\\Swoole\\Coroutine\\run(function(){";

		# Fire up the http client
		$cmd .= "\$client = new \\Swoole\\Coroutine\\Http\\Client(\"{$_ENV['websocket_internal_ip']}\", \"{$_ENV['websocket_internal_port']}\");";

		# Upgrade the connection before trying to push data
		$cmd .= "if(!\$client->upgrade(\"/\")){";
		$cmd .= "\$statusCode = \$client->statusCode;";
		$cmd .= "\$errCode = \$client->errCode;";
		$cmd .= "\$errMsg = \$errCode && function_exists(\"socket_strerror\") ? socket_strerror(\$errCode) : NULL;";
		$cmd .= "fwrite(STDERR, \"WebSocket upgrade failed to {$_ENV['websocket_internal_ip']}:{$_ENV['websocket_internal_port']} (statusCode={\$statusCode}, errCode={\$errCode}\".(\$errMsg ? \", errMsg={\$errMsg}\" : \"\").\")\".PHP_EOL);";
		$cmd .= "\$client->close();";
		$cmd .= "return;";
		$cmd .= "}";

		# If the data being sent is larger than 900 chars, create a tmp file and send the file link instead
		if(strlen($data) > 900){
			//if more than 900 chars is being sent
			$filename = $_ENV['tmp_dir'] . rand();
			file_put_contents($filename, $data);
			$cmd .= "\$client->push(urldecode(file_get_contents(\"{$filename}\")));unlink(\"{$filename}\");";
		}

		# For short messages, just sent the data
		else {
			$cmd .= "\$client->push(urldecode(\"{$data}\"));";
		}

		# Close the connection
		$cmd .= "\$client->close();";

		# And we're done
		$cmd .= "});";

		# Execute the command
		$output = shell_exec("php -r " . escapeshellarg($cmd) . " 2>&1");

		# If there is any output, that's bad news
		if($output){
			throw new \Exception($output);
		}
	}

	/**
	 * Sends a message through the primary HTTPS/WSS listener without launching
	 * a shell and a second PHP process.
	 *
	 * @param array $fd      An array of file descriptors representing the recipients.
	 * @param array $message An array containing the message to be sent to the specified file descriptors.
	 *
	 * @return void
	 *
	 * @throws \Throwable If encoding, connection, delivery, or acknowledgement fails.
	 */
	public function tcpPush(array $fd, array $message): void
	{
		$data = InternalPushProtocol::encodePayload($fd, $message);
		$ip = trim((string)($_ENV["websocket_internal_ip"] ?? "127.0.0.1"));
		$port = filter_var($_ENV["websocket_external_port"] ?? NULL, FILTER_VALIDATE_INT, [
			"options" => [
				"min_range" => 1,
				"max_range" => 65535,
			],
		]);
		$secret = (string)($_ENV["websocket_internal_push_secret"] ?? "");

		if($port === false){
			throw new \RuntimeException("A valid websocket_external_port is required for in-process WebSocket pushes.");
		}
		if(strlen($secret) < 32 || str_contains($secret, "\r") || str_contains($secret, "\n")){
			throw new \RuntimeException("websocket_internal_push_secret must contain at least 32 characters and no line breaks.");
		}

		$context = stream_context_create([
			"ssl" => [
				"verify_peer" => false,
				"verify_peer_name" => false,
				"allow_self_signed" => true,
				"SNI_enabled" => false,
			],
		]);
		$errno = 0;
		$errstr = NULL;
		$socket = @stream_socket_client("tls://{$ip}:{$port}", $errno, $errstr, 0.5, STREAM_CLIENT_CONNECT, $context);
		if(!$socket){
			throw new \RuntimeException("Unable to connect to the primary WebSocket listener at {$ip}:{$port} ({$errno}: {$errstr}).");
		}

		try {
			stream_set_blocking($socket, true);
			stream_set_timeout($socket, 2);
			stream_set_write_buffer($socket, 0);

			$request = "POST /_internal-push HTTP/1.1\r\n"
				. "Host: {$ip}:{$port}\r\n"
				. "Content-Type: application/json\r\n"
				. "Content-Length: " . strlen($data) . "\r\n"
				. "X-Internal-Push-Token: {$secret}\r\n"
				. "Connection: close\r\n\r\n"
				. $data;

			$this->writeSocket($socket, $request);
			[$status_code, $acknowledgement] = $this->readInternalPushResponse($socket);
			if($status_code !== 200){
				throw new \RuntimeException("The internal push endpoint returned HTTP {$status_code}.");
			}
			InternalPushProtocol::assertAcknowledgement($acknowledgement);
		}
		finally {
			fclose($socket);
		}
	}

	/**
	 * @param resource $socket
	 * @return array{0: int, 1: string}
	 */
	private function readInternalPushResponse($socket): array
	{
		$response = "";
		while(!str_contains($response, "\r\n\r\n")){
			$line = fgets($socket, 8192);
			if($line === false){
				$this->throwSocketReadFailure($socket, "The internal HTTPS push endpoint did not return response headers");
			}
			$response .= $line;
			if(strlen($response) > 16384){
				throw new \RuntimeException("The internal HTTPS push endpoint returned oversized response headers.");
			}
		}

		$lines = preg_split("/\r\n/", rtrim($response, "\r\n"));
		$status_line = array_shift($lines);
		if(!is_string($status_line) || !preg_match('/^HTTP\/1\.[01] ([1-5][0-9]{2})(?:\s|$)/', $status_line, $matches)){
			throw new \RuntimeException("The internal HTTPS push endpoint returned an invalid HTTP status.");
		}
		$status_code = (int)$matches[1];

		$headers = [];
		foreach($lines as $line){
			if(!str_contains($line, ":")){
				continue;
			}
			[$name, $value] = explode(":", $line, 2);
			$headers[strtolower(trim($name))] = trim($value);
		}

		$content_length = $headers["content-length"] ?? NULL;
		if(is_string($content_length) && ctype_digit($content_length)){
			$length = (int)$content_length;
			if($length > 65535){
				throw new \RuntimeException("The internal HTTPS push endpoint returned an oversized response.");
			}
			$body = $this->readSocketBytes($socket, $length, "The internal HTTPS push response ended early");
		}
		elseif(str_contains(strtolower((string)($headers["transfer-encoding"] ?? "")), "chunked")){
			$body = $this->readChunkedResponseBody($socket);
		}
		else {
			$body = stream_get_contents($socket, 65536);
			if($body === false){
				$this->throwSocketReadFailure($socket, "The internal HTTPS push endpoint did not return a response body");
			}
		}

		return [$status_code, $body];
	}

	/**
	 * @param resource $socket
	 */
	private function readChunkedResponseBody($socket): string
	{
		$body = "";
		while(true){
			$line = fgets($socket, 128);
			if($line === false){
				$this->throwSocketReadFailure($socket, "The internal HTTPS push response ended early");
			}
			$size_token = trim(explode(";", $line, 2)[0]);
			if($size_token === "" || !ctype_xdigit($size_token)){
				throw new \RuntimeException("The internal HTTPS push endpoint returned invalid chunk framing.");
			}
			$size = hexdec($size_token);
			if($size === 0){
				return $body;
			}
			if($size > 65535 || strlen($body) + $size > 65535){
				throw new \RuntimeException("The internal HTTPS push endpoint returned an oversized response.");
			}
			$body .= $this->readSocketBytes($socket, $size, "The internal HTTPS push response ended early");
			$this->readSocketBytes($socket, 2, "The internal HTTPS push response ended early");
		}
	}

	/**
	 * @param resource $socket
	 */
	private function writeSocket($socket, string $data): void
	{
		$written = 0;
		$length = strlen($data);
		while($written < $length){
			$bytes = fwrite($socket, substr($data, $written));
			if($bytes === false || $bytes === 0){
				$metadata = stream_get_meta_data($socket);
				$reason = !empty($metadata["timed_out"]) ? " (write timed out)" : "";
				throw new \RuntimeException("Unable to write to the internal HTTPS push endpoint{$reason}.");
			}
			$written += $bytes;
		}
		fflush($socket);
	}

	/**
	 * @param resource $socket
	 */
	private function readSocketBytes($socket, int $length, string $failure_message): string
	{
		$data = "";
		while(strlen($data) < $length){
			$chunk = fread($socket, $length - strlen($data));
			if($chunk === false || $chunk === ""){
				$this->throwSocketReadFailure($socket, $failure_message);
			}
			$data .= $chunk;
		}
		return $data;
	}

	/**
	 * @param resource $socket
	 */
	private function throwSocketReadFailure($socket, string $message): void
	{
		$metadata = stream_get_meta_data($socket);
		if(!empty($metadata["timed_out"])){
			throw new \RuntimeException("{$message} within two seconds.");
		}
		if(!empty($metadata["eof"])){
			throw new \RuntimeException("{$message} before closing the connection.");
		}
		throw new \RuntimeException("{$message}.");
	}
}
