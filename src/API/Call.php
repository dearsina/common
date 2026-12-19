<?php


namespace App\Common\API;


use App\ApiPayload\PendingLog;
use App\Common\Exception\BadRequest;
use App\Common\Exception\Unauthorized;
use App\Common\Connection\Connection;
use App\Common\Exception\UnprocessableEntity;
use App\Common\ExceptionHandler;
use App\Common\Geolocation\Geolocation;
use App\Common\Log;
use App\Common\Output;
use App\Common\SQL\Factory;
use App\Common\SQL\mySQL\mySQL;
use App\Common\str;
use App\SubscriptionApiKey\SubscriptionApiKey;

/**
 * Class Call
 *
 * Manages incoming API calls.
 *
 * @package App\Common
 */
class Call {

	/**
	 * @var Log
	 */
	private Log $log;

	/**
	 * @var mySQL
	 */
	private mySQL $sql;

	/**
	 * @var Output
	 */
	private Output $output;

	/**
	 * Holds the current request class instance so post-response hooks can be invoked after
	 * the final API output has been assembled.
	 *
	 * @var object|null
	 */
	private ?object $classInstance = null;

	/**
	 * Contains the current API call connection ID.
	 *
	 * @var string
	 */
	private ?string $connection_id = NULL;

	public function __construct()
	{
		# Required headers to handle API calls
		header("Access-Control-Allow-Origin: *");
		header("Access-Control-Allow-Credentials: true");
		header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
		header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
		header("Content-Type: application/json; charset=UTF-8");
		header("Access-Control-Max-Age: 60");

		# If this is a preflight request, stop right here, all it needs are the above headers
		if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
			exit(0);
		}

		try {
			# Fix up the $_REQUEST array
			$this->alignRequestArray();
		}

		# If the data sent was in the wrong format
		catch(BadRequest $e) {
			# The error code is the HTTP response code
			http_response_code($this->normaliseHttpResponseCode((int)$e->getCode(), 400));

			# The error message can be made public
			$output = [
				"status" => "Bad request",
				"error" => $e->getMessage(),
			];

			# Echo the output to the user
			echo json_encode($output);
			exit(0);
		}

		# Load the ancillary tables
		$this->log = Log::getInstance();
		$this->sql = Factory::getInstance("mySQL", true);
		$this->output = Output::getInstance();
	}

	/**
	 * For reference (from Stripe):
	 * 200 - OK    Everything worked as expected.
	 * 400 - Bad Request    The request was unacceptable, often due to missing a required parameter.
	 * 401 - Unauthorized    No valid API key provided.
	 * 402 - Request Failed    The parameters were valid but the request failed.
	 * 403 - Forbidden    The API key doesn't have permissions to perform the request.
	 * 404 - Not Found    The requested resource doesn't exist.
	 * 409 - Conflict    The request conflicts with another request (perhaps due to using the same idempotent key).
	 * 429 - Too Many Requests    Too many requests hit the API too quickly. We recommend an exponential backoff of
	 * your requests.
	 * 500, 502, 503, 504 - Server Errors
	 *
	 * @param array $a
	 */
	public function handler(array $a): void
	{
		if(class_exists(\App\AccessViolation\Recorder::class)){
			\App\AccessViolation\Recorder::begin($a);
		}
		$request_started_at = str::startTimer();

		/**
		 * The method is placed in a try/catch
		 * to catch any exceptions thrown by system errors.
		 * This way, we don't need to place any try/catch
		 * structures anywhere in the code as everything will
		 * ultimately be caught here.
		 *
		 * Custom API errors are treated together.
		 */

		try {
			# Ensure the API key exists, is valid and has been converted to $user_id/$role global variables
			$this->alignAccess();
			$this->registerFallbackPayloadLog($a);

			# Make the request
			$result = $this->request($a);

			# Get the response
			$output = $this->response($result);

			# Set the response code to OK
			http_response_code(200);
		}

			/**
			 * Unauthorized exceptions are treated separately
			 * because we will need to log the connection
			 * that wasn't captured
			 * (even though we don't have a user_id).
			 */
		catch(Unauthorized $e) {
			$this->connection_id = Connection::open();

			# The error code is the HTTP response code
			http_response_code($this->normaliseHttpResponseCode((int)$e->getCode(), 401));

			# The error message can be made public
			$output = [
				"status" => "Unauthorised",
				"error" => $e->getMessage(),
			];
		}

		catch(UnprocessableEntity $e){
			# The error code is the HTTP response code
			http_response_code($this->normaliseHttpResponseCode((int)$e->getCode(), 422));

			# The error message is already formatted as a JSON
			$output = json_decode($e->getMessage(), true);
		}

		# All other exceptions are caught here
		catch(\Exception $e) {
			# Throw a 500 Internal Server Error
			http_response_code($this->normaliseHttpResponseCode((int)$e->getCode(), 500));

			# Log the error for closer examination
			ExceptionHandler::logException("API", $e);

			switch($e->getCode()){
			case 400:
				$status = "Bad request";
				break;
			case 404:
				$status = "Not found";
				break;
			case 410:
				$status = "Gone";
				break;
			case 500:
				$status = "Internal server error";
				break;
			default:
				$status = "Error";
				break;
			}

			# DEV or non-500 error: Send a detailed message to the API requester
			if(str::isDev() || $e->getCode() != 500){
				$output = [
					"status" => $status,
					"error" => $e->getMessage(),
				];
			}

			# PROD: Send a generic message to the API requester
			else {
				$output = [
					"status" => $status,
					"message" => "An unexpected error has occurred. Our engineers have been notified. Please try again shortly.",
				];
			}
		}

		# Allow request handlers to queue any response-aware async work before the body is emitted
		$this->queueResponseAwareWork($output, str::stopTimer($request_started_at));

		# Echo the output to the user
		echo json_encode($output);

		# Log the connection close, and record the response code
		if($this->connection_id){
			// Ensue there is a connection ID
			Connection::close($this->connection_id, [
				"response_code" => http_response_code(),
			]);
		}

		# Close the database connection
		$this->sql->disconnect();
	}

	/**
	 * Make the API call request.
	 * Will return a boolean TRUE or FALSE,
	 * resulting from the method run.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws BadRequest
	 */
	private function request(array $a): bool
	{
		# Extract the vars
		extract($a);

		# If a blank request is sent, assume an error
		if(!$rel_table
			&& !$rel_id
			&& !$action
			&& !$vars){
			throw new BadRequest("No request sent.");
		}

		if(!$classPath = str::findClass($rel_table)){
			//if a class doesn't exist
			throw new BadRequest("Invalid request class sent.");
		}

		# Create a new instance of the class
		$this->classInstance = new $classPath();

		# If an action has been provided and it's a valid method
		if($method = str::getMethodCase($action)){
			if(str::methodAvailable($this->classInstance, $method)){
				return (bool)$this->classInstance->$method($a);
			}
		}

		# Otherwise, fall back to "view", the default method
		if(str::methodAvailable($this->classInstance, "view")){
			return (bool)$this->classInstance->view($a);
		}

		# Failing that, throw an error
		throw new BadRequest("Invalid request method sent.");
	}

	/**
	 * Invokes any optional response-aware hooks on the request handler.
	 *
	 * This is currently used by the client and client-document API endpoints to queue
	 * asynchronous payload logging only after the final response body and HTTP response
	 * code are known. Failures in this ancillary path are logged but must never replace
	 * the primary API response.
	 *
	 * @param array      $output             The final API response body about to be JSON-encoded.
	 * @param float|null $processing_seconds The total request duration in seconds.
	 *
	 * @return void
	 */
	private function queueResponseAwareWork(array $output, ?float $processing_seconds = null): void
	{
		try {
			PendingLog::queue($output, (int)http_response_code(), $processing_seconds);
		}
		catch(\Throwable $throwable) {
			$this->logAuxiliaryThrowable("API payload log", $throwable);

			try {
				PendingLog::discard();
			}
			catch(\Throwable $cleanup_throwable) {
				$this->logAuxiliaryThrowable("API payload log cleanup", $cleanup_throwable);
			}
		}
	}

	/**
	 * Registers a minimal payload-log context for the current authenticated API request.
	 *
	 * Endpoint-specific handlers may later replace this with richer workflow, location, and
	 * client context once they have resolved those details. The fallback exists so requests
	 * that fail before module-specific registration, such as generic 400 responses, still
	 * get a payload-log row.
	 *
	 * @param array $a The current request array.
	 *
	 * @return void
	 */
	private function registerFallbackPayloadLog(array $a): void
	{
		global $subscription_id;
		global $subscription_api_key_token;
		$route = self::getPayloadLogRoute($a);

		PendingLog::set([
			'subscription_id' => $subscription_id,
			'workflow_id' => NULL,
			'location' => NULL,
			'client_id' => NULL,
			'api_key' => $subscription_api_key_token ?: NULL,
			'endpoint' => $this->getFallbackPayloadLogEndpoint($a),
			'rel_table' => $route['rel_table'],
			'rel_id' => $route['rel_id'],
			'action' => $route['action'],
			'ip_address' => Geolocation::getIp(),
			'payload' => is_array($a['vars'] ?? NULL) ? $a['vars'] : [],
		]);
	}

	/**
	 * Builds the canonical endpoint string stored on fallback payload-log rows.
	 *
	 * When the request has already been aligned, we prefer the normal `rel_table/rel_id/action`
	 * format. Otherwise we fall back to the raw redirected API path so malformed requests
	 * can still be attributed to a route.
	 *
	 * @param array $a The current request array.
	 *
	 * @return string The endpoint identifier for the payload log.
	 */
	private function getFallbackPayloadLogEndpoint(array $a): string
	{
		if($endpoint = self::buildPayloadLogEndpoint($a)){
			return $endpoint;
		}

		return trim((string)($_SERVER['REDIRECT_URL'] ?? 'api'), '/') ?: 'api';
	}

	/**
	 * Builds the canonical endpoint string stored on API payload log rows.
	 *
	 * The route is normalised into `rel_table/rel_id/action` order, with blank trailing or
	 * missing segments omitted so partial routes such as `client/{workflow_id}` or
	 * `client/get` still render cleanly.
	 *
	 * @param array       $a                 The current request array.
	 * @param string|null $default_rel_table Optional fallback rel_table when none was supplied.
	 *
	 * @return string The canonical endpoint identifier, or an empty string when no route data exists.
	 */
	public static function buildPayloadLogEndpoint(array $a, ?string $default_rel_table = NULL): string
	{
		$segments = array_values(array_filter(self::getPayloadLogRoute($a, $default_rel_table), function($segment){
			return $segment !== NULL && $segment !== '';
		}));

		return implode('/', $segments);
	}

	/**
	 * Extracts the route fragments that identify an API request for payload logging.
	 *
	 * The route is stored both as a single human-readable endpoint string and as separate
	 * columns so usage filtering can ignore dynamic rel_ids such as client UUIDs.
	 *
	 * @param array       $a                 The current request array.
	 * @param string|null $default_rel_table Optional fallback rel_table when none was supplied.
	 *
	 * @return array The normalised `rel_table`, `rel_id`, and `action` fragments.
	 */
	public static function getPayloadLogRoute(array $a, ?string $default_rel_table = NULL): array
	{
		return [
			'rel_table' => ($a['rel_table'] ?? NULL) ?: $default_rel_table,
			'rel_id' => ($a['rel_id'] ?? NULL) ?: NULL,
			'action' => ($a['action'] ?? NULL) ?: NULL,
		];
	}

	/**
	 * Normalises auxiliary hook failures into the exception logger.
	 *
	 * The shared exception logger accepts `\Exception` instances only, while the response
	 * hook protects the primary API response path against any `\Throwable`.
	 *
	 * @param string     $origin    The origin label to include in the exception log.
	 * @param \Throwable $throwable The failure encountered while running ancillary work.
	 *
	 * @return void
	 */
	private function logAuxiliaryThrowable(string $origin, \Throwable $throwable): void
	{
		if($throwable instanceof \Exception){
			ExceptionHandler::logException($origin, $throwable);
			return;
		}

		ExceptionHandler::logException($origin, new \Exception($throwable->getMessage(), (int)$throwable->getCode(), $throwable));
	}

	private function response($success): array
	{
		$output = $this->output->get();

		if($output['status']){
			//if the status has already been set
		} else if($success === true){
			$output['status'] = "Success";
		} else if($this->log->hasFailures()){
			//if there are any errors
			$this->log->logFailures();
			//alert them for posterity
			$output['status'] = "Error";
		} else if($success === false){
			$output['status'] = "Error";
		}

		return $output;
	}

	/**
	 * Ensure API key is valid and active.
	 * Set the global subscription ID.
	 *
	 * @throws \App\Common\Exception\Unauthorized
	 */
	private function alignAccess(): void
	{
		global $subscription_api_key_context, $subscription_api_key_token;
		$subscription_api_key_context = $subscription_api_key_token = NULL;

		# Ensure the Authorization header has been sent
		if(!$this->getAuthorizationHeader()){
			throw new Unauthorized("No Authorization header sent.");
		}

		# Ensure a valid Bearer token has been sent
		if(!$api_key = $this->getBearerToken()){
			throw new Unauthorized("No Bearer token sent.");
		}

		# Ensure the API key is valid
		if(!$subscription_api_key = SubscriptionApiKey::getByToken($api_key)){
			throw new Unauthorized("The API key supplied is not valid.", "Invalid API key [{$api_key}] supplied");
		}

		if(!$subscription = $subscription_api_key['subscription']){
			throw new Unauthorized("The API key supplied is not valid.", "API key [{$api_key}] is no longer attached to a valid subscription.");
		}

		# Ensure the subscription is active
        // TODO: remove overdue from this list
		if(!in_array($subscription['status'], ["trial", "active", "closing", "closing", "exempt", "overdue"])){
			throw new Unauthorized(
			"The subscription is {$subscription['status']} and the API is no longer accessible.",
			"Subscription ID [{$subscription['subscription_id']}] API still active, subscription is {$subscription['status']}.");
		}

		# Make the subscription ID itself global
		global $subscription_id;
		$subscription_id = $subscription['subscription_id'];

		$subscription_api_key_context = $subscription_api_key;

		$subscription_api_key_token = $api_key;

		# Log the API call connection
		$this->connection_id = Connection::open();
	}

	/**
	 * Ensures only valid HTTP response codes are set on the response before auxiliary
	 * logging reads them back.
	 *
	 * PHP leaves the current status in place when fed an invalid code, which can cause
	 * error responses to be recorded as `200` in downstream logs.
	 *
	 * @param int $response_code The candidate response code from an exception.
	 * @param int $fallback      The safe status code to use when the candidate is invalid.
	 *
	 * @return int A valid HTTP response code.
	 */
	private function normaliseHttpResponseCode(int $response_code, int $fallback): int
	{
		if($response_code >= 100 && $response_code <= 599){
			return $response_code;
		}

		return $fallback;
	}

	/**
	 * Checks to see if the authorization header exists,
	 * returns the value if it does.
	 *
	 * @return string|null
	 */
	private function getAuthorizationHeader(): ?string
	{
		if(isset($_SERVER['Authorization'])){
			return trim($_SERVER["Authorization"]);
		}

		# Nginx or fast CGI
		if(isset($_SERVER['HTTP_AUTHORIZATION'])){
			return trim($_SERVER["HTTP_AUTHORIZATION"]);
		}

		# Apache
		if(function_exists('apache_request_headers')){
			$headers = array_change_key_case(apache_request_headers(), CASE_LOWER);
			if(isset($headers['authorization'])){
				return trim($headers['authorization']);
			}
		}

		return NULL;
	}

	/**
	 * Get bearer token if it exists.
	 *
	 * @return string|null
	 * @throws \App\Common\Exception\Unauthorized
	 */
	function getBearerToken(): ?string
	{
		# Ensure a header was sent
		if(!$token = $this->getAuthorizationHeader()){
			return NULL;
		}

		if(preg_match('/Bearer\s(\S+)/', $token, $matches)){
			// If the string is prefixed with "Bearer ", remove it
			$token = $matches[1];
		}

		# Ensure the token is not just "Bearer"
		if(strpos($token, "Bearer") !== FALSE){
			return NULL;
		}

		# Ensure the token is a UUID
		if(!str::isUuid($token)){
			throw new Unauthorized("Unrecognisable API token.", "API key [{$this->getAuthorizationHeader()}] attempted sent.");
		}

		return $token;
	}

	/**
	 * Aligns the $_REQUEST array from the API request
	 * to mimic that of an AJAX request.
	 */
	private function alignRequestArray(): void
	{
		if($_GET){
			throw new BadRequest("Send requests as multipart/form-data via POST, instead of as GET query parameters.");
		}

		# Explode the URL
		$hash = array_filter(explode("/", $_SERVER['REDIRECT_URL']));

		# Reset the $_REQUEST array
		unset($_REQUEST);

		# The first section is always the rel_table
		$_REQUEST['rel_table'] = $hash[1];

		# Three-part routes follow the canonical `rel_table/rel_id/action` shape,
		# even when the rel_id is not a UUID. This is required for public custom
		# identifiers such as workflow version set short codes:
		# - /client/{workflow-short-code}/insert
		# - /webhook/{workflow-short-code}/insert
		#
		# Two-part routes still mean `rel_table/action`, for endpoints like:
		# - /client/get
		# - /client/remove
		// A direct document request is identified by its API name. Keep it out of
		// action dispatch even when the name matches a public controller method.
		if($hash[1] === 'doc_request'){
			$_REQUEST['rel_id'] = $hash[2];
			$_REQUEST['action'] = 'view';
		}
		else if(!empty($hash[3])){
			$_REQUEST['rel_id'] = $hash[2];
			$_REQUEST['action'] = $hash[3];
		}
		else if(\App\Common\str::isUuid($hash[2] ?? NULL)){
			$_REQUEST['rel_id'] = $hash[2];
		}
		else {
			$_REQUEST['action'] = $hash[2] ?? NULL;
		}

		# All posted key-value pairs and all files are joined together as vars
		$_REQUEST['vars'] = array_merge($_POST, $_FILES);
	}
}
