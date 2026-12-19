<?php


namespace App\Common\User;

use App\Common\Exception\AuthenticationRequired;
use App\Common\Geolocation\Geolocation;
use App\Common\Prototype;
use App\Common\Connection\Connection;
use App\Common\Email\Email;
use App\Common\href;
use App\Navigation\Navigation;
use App\Common\Process;
use App\Common\RemoteStorage\RemoteStorage;
use App\Common\str;
use App\Common\UserRole\UserRole;
use App\UI\Form\Form;
use App\UI\Icon;
use App\UI\Page;
use App\UI\Table;
use Exception;

/**
 * Class User
 *
 * Handles User affairs
 *
 * @package App\Common\User
 */
class User extends Prototype {
	/**
	 * The threshold where which a user's action is ignored.
	 * The recommended default is 0.5.
	 */
	const recaptchaThreshold = 0.5;

	/**
	 * The number of days a password is valid
	 * before it expires, if the password expiry
	 * flag is set.
	 */
	const DATE_EXPIRY_LENGTH = 60;

	/**
	 * The number of failed login attempts
	 * before the user is locked out.
	 */
	const MAX_FAILED_LOGIN_ATTEMPTS = 3;

	/**
	 * @return Card
	 */
	public function card()
	{
		return new Card();
	}

	/**
	 * @return Modal
	 */
	public function modal()
	{
		return new Modal();
	}

	/**
	 * View a list of all users.
	 * Filters can be applied.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function all(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "CRUD")){
			return $this->accessDenied($a);
		}

		$page = new Page([
			"title" => "All users",
			"icon" => Icon::get("plan"),
		]);

		$page->setGrid([
			"html" => $this->card()->all($a),
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * Called by the user//all javascript,
	 * to get batches of users.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function getUsers(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "CRUD")){
			return $this->accessDenied($a);
		}

		/**
		 * The base query is the base of the search
		 * query to run to get the results, it will
		 * be supplemented with vars are where clauses.
		 */
		$base_query = [
			"include_meta" => true,
			"table" => $rel_table,
		];

		# Fatten the base query with prepare()
		Info::prepare($base_query, NULL);

		/**
		 * The row handler gets one row of data from SQL,
		 * and its job is to format the row and return
		 * an array of metadata in addition to the column
		 * values to feed to the Grid() class.
		 *
		 * @param array $cols
		 *
		 * @return array
		 */
		$row_handler = function(array $cols) use ($rel_table){
			if(!$this->permission()->get($rel_table, $cols["{$rel_table}_id"], "R")){
				//if the user doesn't have access to this row
				throw new \Exception("You do not have access to this user.");
			}
			return $this->rowHandler($cols);
		};

		# This line is all that is required to respond to the page request
		Table::managePageRequest($a, $base_query, $row_handler);

		return true;
	}

	/**
	 * Gets info on a single user based on the user ID.
	 * If no ID is supplied, assumes it means the current
	 * logged in user (from global $user_id).
	 *
	 * @param string|null $user_id
	 *
	 * @return array
	 */
	public function get(?string $user_id = NULL): ?array
	{
		if(!$user_id){
			global $user_id;
		}

		if(!$user_id){
			return NULL;
		}

		return $this->info("user", $user_id);
	}

	/**
	 * Get a given user's name.
	 * If no ID is supplied, assumes it means the current
	 * logged-in user (from global $user_id).
	 *
	 * @param string|null $user_id
	 *
	 * @return string|null
	 */
	public function getName(?string $user_id = NULL): ?string
	{
		if(!$user = $this->get($user_id)){
			return NULL;
		}
		return $user['name'];
	}

	/**
	 * Returns a given (or global) user's email address.
	 *
	 * @param string|null $user_id
	 *
	 * @return string|null
	 */
	public function getEmail(?string $user_id = NULL): ?string
	{
		if(!$user = $this->get($user_id)){
			return NULL;
		}
		return $user['email'];
	}

	/**
	 * Returns a given (or global) user's language ID.
	 *
	 * @param string|null $user_id
	 *
	 * @return string|null
	 */
	public function getLanguageId(?string $user_id = NULL): ?string
	{
		if(!$user = $this->get($user_id)){
			return NULL;
		}
		return $user['language_id'] ?: $user['sso_data']['language'];
	}

	public function rowHandler(array $cols, ?array $a = []): array
	{
		$info = new Info();
		$info->format($cols);

		$row["First name"] = [
			"col_name" => "first_name",
			"html" => $cols['first_name'],
			"hash" => [
				"rel_table" => "user",
				"rel_id" => $cols['user_id'],
			],
		];

		$row["Last name"] = [
			"col_name" => "last_name",
			"html" => $cols['last_name'],
			"hash" => [
				"rel_table" => "user",
				"rel_id" => $cols['user_id'],
			],
		];

		$row["Email address"] = [
			"col_name" => "email",
			"html" => $cols['email'],
			"copy" => true,
			"sm" => "3",
		];

		$row["Mobile"] = [
			"col_name" => "phone",
			"html" => $cols['phone'],
			"url" => "tel:{$cols['phone']}",
			"copy" => true,
			"sm" => 2,
		];

		$row['Registered'] = [
			"col_name" => "created",
			"html" => (new \DateTime($cols['created']))->format("j F Y"),
			"alt" => $cols['created'],
			"value" => $cols['created'],
		];

		$row['Verified'] = [
			"col_name" => "verified",
			"html" => $cols['verified'] ? (new \DateTime($cols['verified']))->format("j F Y") : false,
			"alt" => $cols['verified'],
			"value" => $cols['verified'],
		];

		$row[""] = [
			"sortable" => false,
			"buttons" => $this->getRowButtons($cols),
		];

		return $row;
	}

	public function getRowButtons(array $cols, ?array $a = []): array
	{
		$buttons[] = [
			"icon" => Icon::get("pencil"),
			"title" => "Edit...",
			"hash" => [
				"rel_table" => "user",
				"rel_id" => $cols['user_id'],
				"action" => "edit",
			],
		];

		if(!$cols['verified']){
			$buttons[] = [
				"icon" => Icon::get("send"),
				"title" => "Send welcome email...",
				"alt" => "Send a welcome email to the user with a link to verify their account.",
				"hash" => [
					"rel_table" => "user",
					"rel_id" => $cols['user_id'],
					"action" => "send_welcome_email",
				],
				"approve" => [
					"icon" => Icon::get("send"),
					"title" => "Send welcome email?",
					"message" => [
						"{$cols['name']} will receive an email welcoming them to {$_ENV['title']} and a link to verify their account.",
					],
				],
			];
			$approve = [
				"icon" => Icon::get("bin"),
				"colour" => "red",
				"title" => "Remove unverified user?",
				"message" => [
					"The user will not be notified. Removing this unverified user cannot be undone.",
				],
			];

		}
		else {
			$approve = [
				"icon" => Icon::get("bin"),
				"colour" => "red",
				"title" => "Remove verified user?",
				"message" => [
					"The user will not be notified. Removing this verified user cannot be undone.",
				],
			];
		}

		$buttons[] = [
			"icon" => Icon::get("remove"),
			"title" => "Remove user...",
			"hash" => [
				"rel_table" => "user",
				"rel_id" => $cols['user_id'],
				"action" => "remove",
				"vars" => [
					"callback" => str::generate_uri([
						"rel_table" => "user",
						"action" => "all",
					], true),
				],
			],
			"approve" => $approve,
		];

		return $buttons;
	}

	/**
	 * @return UserRole
	 */
	public function userRole()
	{
		return new UserRole();
	}

	public function view(array $a): bool
	{
		extract($a);

		# rel_id is optional, use global if not found
		if(!$rel_id){
			global $user_id;
			$rel_id = $user_id;
		}

		if(!$this->permission()->get($rel_table, $rel_id, "R")){
			return $this->accessDenied($a);
		}

		$user = $this->info("user", $rel_id);

		# Get the user's current role
		global $role;

		$page = new Page([
			"icon" => $user['user_role'][array_search($role, array_column($user['user_role'], "role"))]['icon'],
			"alt" => "You are currently logged in as a {$user['last_role']}",
			"title" => str::title($user['name'], true),
			"subtitle" => "You first registered on {$_ENV['title']} " . str::ago($user['created']),
		]);

		$page->setGrid([[
			"html" => $this->card()->user($user),
			"sm" => 6,
		]]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * Edit one cron job. Will open a modal.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function edit(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$this->output->modal($this->modal()->edit($a));

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/**
	 * Edit user email. Will open a modal.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function editEmail(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$this->output->modal($this->modal()->editEmail($a));

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	public function editSignature(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$this->output->modal($this->modal()->editSignature($a));

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/**
	 * Edit user password. Will open a modal.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function editPassword(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$this->output->modal($this->modal()->editPassword($a));

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/**
	 * Edit user language. Will open a modal.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function editLanguage(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$this->output->modal($this->modal()->editLanguage($a));

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/**
	 * Update a user's details (except email, password).
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function update(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		if(!$this->cleanUpName($vars['first_name'], ".modal-body")){
			return true;
		}

		if(!$this->cleanUpName($vars['last_name'], ".modal-body")){
			return true;
		}

		# The three fields anyone can update
		$set = [
			"first_name" => $vars['first_name'],
			"last_name" => $vars['last_name'],
			"phone" => $vars['phone'],
		];

		if($this->permission()->get($rel_table)){
			//if the user has elevated permissions

			# Get the user being updated
			$user = $this->get($rel_id);

			if($user['email'] != $vars['email']){
				//if the email address has been changed
				if($user['verified'] && $user['email']){
					//if this is a verified user
					$a['vars']['new_email'] = $vars['email'];

					# Kick off the process to update the email
					if(!$this->sendEmailUpdateEmail($a, true)){
						return false;
					}
				}
				else {
					//if this is an unverified user
					$set['email'] = $vars['email'];
					//Unverified user's email addresses can be updated immediately
				}
			}
		}

		# Update the user
		$this->sql->update([
			"table" => $rel_table,
			"set" => $set,
			"id" => $rel_id,
		]);

		# Closes the (top-most) modal
		$this->output->closeModal();

		# If there is a callback, use it
		if($this->hash->getCallback()){
			$this->hash->set($this->hash->getCallback());
		}
		else {
			//Otherwise just refresh the current page
			$this->hash->set("refresh");
		}

		return true;
	}

	/**
	 * Removes UNVERIFIED users only.
	 * All other users can be closed, but cannot be removed.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function remove(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "D")){
			return $this->accessDenied();
		}

		$user = $this->info($rel_table, $rel_id);

		if(!$this->is("admin") && $user['verified']){
			throw new \Exception("Only unverified users can be removed.");
		}

		$this->removeUser($user['user_id']);

		# Inform user that removal is complete
		$this->log->info([
			"title" => "User removed",
			"message" => "The user account belonging to <b>{$user['name']}</b> was removed.",
		]);

		# Callback to wherever
		if($vars['callback']){
			$this->hash->set($vars['callback']);
		}
		else if($this->permission()->get($rel_table)){
			$this->hash->set([
				"rel_table" => $rel_table,
				"action" => "all",
			]);
		}
		else {
			$this->hash->set([
				"rel_table" => "home",
			]);
		}

		# Update the navigation
		Navigation::update();

		return true;
	}

	/**
	 * Removes the user from the database.
	 *
	 * @param $user_id
	 */
	private function removeUser(string $user_id): void
	{
		# Remove the user
		$this->sql->remove([
			"table" => "user",
			"id" => $user_id,
			"user_id" => $this->user->getId() ?: $user_id,
		]);

		# Remove all permissions related
		$this->permission()->remove("user", $user_id);

		# Remove roles attached to the user
		$this->sql->remove([
			"table" => "user_role",
			"where" => [
				"user_id" => $user_id,
			],
			"user_id" => $this->user->getId() ?: $user_id,
		]);
	}

	/**
	 * Closes verified accounts
	 * if they don't have any active subscriptions
	 * or seats.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function close(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "D")){
			return $this->accessDenied($a);
		}

		$user = $this->info($rel_table, $rel_id);

		# Check to see if there are any seats to remove also
		if($seats_count = $this->sql->select([
			"count" => true,
			"table" => "subscription_seat",
			"where" => [
				"user_id" => $user['user_id'],
			],
		])){
			# Remove all relevant seats
			if(!$this->sql->remove([
				"table" => "subscription_seat",
				"where" => [
					"user_id" => $user['user_id'],
				],
			])){
				return false;
			}
			$narrative[] = str::were($seats_count, "seat", true) . " removed.";
		}

		# Log user out (so that all cookies are removed)
		if($user['user_id'] == $this->user->getId()){
			// But only if it's the current user
			$this->logout($a, true);
		}

		# Remove user from the database
		$this->removeUser($user['user_id']);

		$narrative[] = "Your account has been closed.";

		$this->log->info([
			"icon" => "power-off",
			'title' => 'Good bye!',
			'message' => implode(" ", $narrative),
		]);

		# Set the hash to the front page
		$this->hash->set("https://" . str::getRegisteredDomain());

		return true;
	}

	public function disconnectSso(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "D")){
			return $this->accessDenied($a);
		}

		$user = $this->info($rel_table, $rel_id);

		$this->sql->update([
			"table" => "user",
			"set" => [
				"sso_id" => NULL,
				"oauth_token_id" => NULL,
			],
			"id" => $rel_id,
		]);

		# Log user out (so that all cookies are removed)
		$this->logout($a, true);

		# If the user has a password, they can now revert back to using that to log in
		if($user['password']){
			$this->log->info([
				"icon" => "power-off",
				'title' => 'Single sign-on disconnected',
				'message' => 'You have been disconnected from your single sign-on provider. Please log in again using your username and password.',
			]);
		}

		else {
			# As the user doesn't have a password, they need to set one
			$this->sendResetPasswordEmail(["vars" => ["email" => $user['email']]]);

			$this->log->info([
				"icon" => "power-off",
				'title' => 'Single sign-on disconnected',
				'message' => "You have been disconnected from your single sign-on provider.
				As you hadn't set a password, a password reset link has been sent to your email address.
				Please follow the link to set a password and log in again.",
			]);
		}

		# Go back to the log-in page
		$this->hash->set([
			"rel_table" => "user",
			"action" => "login",
		]);

		return true;
	}

	/**
	 * Toggle a user's 2FA setting
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function toggle2FA(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "U")){
			return $this->accessDenied();
		}

		$user = $this->info($rel_table, $rel_id);

		if($user['2fa_enabled']){
			$set = ["2fa_enabled" => NULL];
		}
		else {
			$set = ["2fa_enabled" => true];
		}

		$this->sql->update([
			"table" => $rel_table,
			"set" => $set,
			"id" => $rel_id,
		]);

		$this->hash->set(-1);

		return true;
	}

	public function togglePasswordExpiry(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "U")){
			return $this->accessDenied();
		}

		$user = $this->info($rel_table, $rel_id);

		if($user['password_expiry']){
			$set = ["password_expiry" => NULL];
		}
		else {
			$set = [
				["`{$rel_table}`.`password_expiry` = DATE_ADD( NOW(), INTERVAL " . User::DATE_EXPIRY_LENGTH . " DAY)"],
			];
		}

		$this->sql->update([
			"table" => $rel_table,
			"id" => $rel_id,
			"set" => $set,
		]);

		$this->hash->set(-1);

		return true;
	}

	/**
	 * Login form.
	 * Presented to the user when wanting to log in, or when credentials have expired.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function login(array $a): bool
	{
		extract($a);

		$page = new Page();

		$page->setGrid([
			"row_class" => "justify-content-md-center",
			"row_style" => [
				"height" => "85% !important",
			],
			"html" => [
				"sm" => 4,
				"class" => "fixed-width-column my-auto",
				"html" => $this->card()->login($a),
			],
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	public function loggedOut(array $a): bool
	{
		return $this->login($a);
	}

	/**
	 * Cleans out all variables and sets to hash to logout,
	 * which will trigger a clean up of the UI also.
	 *
	 * @param      $a
	 * @param bool $silent If TRUE, no message will be sent to the user
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function logout($a, $silent = NULL)
	{
		extract($a);

		# User is actively logged in
		global $user_id;

		# User is logged in via cookies only
		if(!$user_id
			&& $_COOKIE['session_id']
			&& $user = $this->sql->select([
				"table" => "user",
				"where" => [
					"session_id" => hash("sha256", $_COOKIE['session_id']),
					"user_id" => $_COOKIE['user_id'],
					["session_id", "IS NOT", NULL],
				],
				"limit" => 1,
			])){
			/**
			 * If the user has been logged out of sessions,
			 * but still has an active cookie, this is an
			 * alternative way of getting their user_id.
			 */
			$user_id = $user['user_id'];
		}

		$this->hash->set([
			"rel_table" => "user",
			"action" => "logged_out",
		]);

		//		$this->hash->set("https://kycdd.co.za");

		if(!$user_id){
			//if there is still no user id
			if(!$silent){
				$this->log->info([
					"icon" => "power-off",
					'title' => 'You are already logged off',
					'message' => "You are already logged off and don't need to do it again.",
				]);
			}

			# Update the navigation
			Navigation::update();

			return true;
		}

		# Ensure cookie related variables are cleared
		if(!$this->sql->update([
			"table" => "user",
			"set" => [
				"session_id" => NULL,
				"key" => NULL,
			],
			"id" => $user_id,
		])){
			return false;
		}

		$remove = ['user_id', 'role', 'session_id', 'subscription_id'];
		foreach($remove as $var){
			global $$var;
			$GLOBALS[$var] = NULL;
			unset($GLOBALS[$var]); //If a globalized variable is unset() inside of a function, only the local variable is destroyed.
			unset($_SESSION[$var]);
			unset($_COOKIE[$var]);
			$this->setCookie($var, "", true);
			unset($$var);
		}

		# Update the navigation
		Navigation::update();

		if(!$silent){
			$this->log->info([
				"icon" => "power-off",
				'title' => 'Good bye!',
				'message' => 'You have been logged out.',
			]);
		}

		return true;
	}

	/**
	 * This method is for elevated users only,
	 * creating other users. For users registering,
	 * use user//register.
	 *
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function new(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table)){
			return $this->accessDenied($a);
		}

		$this->output->modal($this->modal()->new($a));

		$this->hash->set(-1);
		$this->hash->silent();

		return true;
	}

	/**
	 * Registering a new user.
	 *
	 * @param $a
	 *
	 * @return bool
	 */
	public function register($a)
	{
		if(is_array($a))
			extract($a);

		$page = new Page([
			//			"title" => "Register",
			//			"subtitle" => "Fill in the details below to register.",
			//			"icon" => "user-plus"
		]);

		$page->setGrid([
			"row_class" => "justify-content-md-center",
			"row_style" => [
				"height" => "85% !important",
				"align-items" => "center",
			],
			"html" => [
				"sm" => 4,
				"class" => "fixed-width-column",
				"html" => $this->card()->register($a),
			],
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * Checks to see if each one of the fields
	 * is found in the vars, or else raises an error,
	 * unless set to silent.
	 *
	 * @param array $fields Numerical array of variable key names
	 * @param array $vars   Variable key-value pairs to look for fields in
	 * @param null  $silent If set to TRUE, will suppress any errors on error.
	 *
	 * @return bool Returns TRUE if all fields are present, FALSE if otherwise
	 */
	private function formComplete(array $fields, array $vars, $silent = NULL)
	{
		if(empty($fields)){
			return true;
		}
		foreach($fields as $field){
			if($vars[$field]){
				continue;
			}
			if(!$silent){
				$field = str::title($field);
				$this->log->error([
					"title" => "{$field} missing",
					"message" => "The {$field} value is missing.",
				]);
				$missing_field = true;
			}
		}

		if($missing_field){
			return false;
		}

		return true;
	}

	/**
	 * Given a response, an action and a callback array,
	 * checks to see if the reCAPTCHA response is legit,
	 * and checks if the score is above the threshold.
	 * <code>
	 * # Ensure reCAPTCHA is validated
	 * if(!$this->validateRecaptcha($vars['recaptcha_response'], "insert_user", $hash)){
	 *    return false;
	 * }
	 * </code>
	 *
	 * @param string $response
	 * @param string $action
	 * @param mixed  $hash
	 *
	 * @return bool
	 * @throws Exception
	 */
	private function validateRecaptcha(string $response, string $action, $hash = NULL)
	{
		# Get the reCAPTCHA score
		if(!$score = $this->getRecaptchaScore($response, $action)){
			//If a score was not received
			if($hash){
				$this->hash->set($hash);
			}
			$this->log->warning([
				"message" => "Please try again.",
			]);
			return false;
		}

		if($score < self::recaptchaThreshold){
			//if the score is below the reCAPTCHA threshold
			$this->log->error("Computer says no.");
			return false;
		}

		return true;
	}

	/**
	 * For when users are created internally.
	 *
	 * @param array $a
	 *
	 * @return bool|string
	 * @throws Exception
	 */
	public function insert(array $a, ?bool $silent = NULL)
	{
		extract($a);

		if(!$silent){
			if(!$this->permission()->get("user")){
				return $this->accessDenied($a);
			}
		}
		// We're going to skip authentication if we're silent

		# Check to see if the user has already registered (based on email alone)
		if($user = $this->getUserFromEmail($vars['email'])){
			//If the email is already in use
			if($this->permission()->get("user", $user['user_id'], "R")){
				$registered_user = href::a([
					"html" => $user['name'],
					"hash" => [
						"rel_table" => "user",
						"rel_id" => $user['user_id'],
					],
				]);
				$message = "This email address already belongs to registered user {$registered_user}.";
			}
			else {
				$message = "This email address already belongs to a registered user.";
			}
			$this->log->warning([
				"container" => ".modal-body",
				"title" => "Email already in use",
				"message" => $message,
			]);
			return false;
			//Email addresses must be unique
		}

		# Create a random key for the verification process
		$key = str::uuid();

		# Insert the new user, get the new user_id
		$user_id = $this->sql->insert([
			"table" => 'user',
			"set" => [
				"first_name" => $vars['first_name'],
				"last_name" => $vars['last_name'],
				"email" => $vars['email'],
				"phone" => $vars['phone'],
				"last_role" => "user",
				"2fa_enabled" => ['app' => true, 'email' => false],
				"key" => $key,
			],
		]);

		# Give the user permission to their own account
		$this->permission()->set("user", $user_id, "rud", $user_id);

		# Create the link between the user and the user type
		$this->sql->insert([
			"table" => "user_role",
			"set" => [
				"user_id" => $user_id,
				"rel_table" => "user",
				"rel_id" => $user_id,
			],
		]);

		if($vars['welcome_email']){
			//If a welcome email is to be sent
			$a['rel_id'] = $user_id;
			if(!$this->sendWelcomeEmail($a)){
				return false;
			}
		}

		# If silent, just return the new user ID
		if($silent){
			return $user_id;
		}

		$this->output->closeModal();

		$this->hash->set([
			"rel_table" => "user",
			"rel_id" => $user_id,
		]);

		return true;
	}

	/**
	 * Given a portion of a name, cleans it up:
	 *  - Will error if a non-character character is found.
	 *  - Will capitalise names where possible.
	 *
	 * @param string      $name
	 * @param string|null $container
	 *
	 * @return bool
	 */
	private function cleanUpName(string &$name, ?string $container = ".card-body"): bool
	{
		$pattern = /** @lang PhpRegExp */
			"/["
			. "\x{0000}-\x{001F}" // System commands
			. "\x{0022}-\x{0026}" // "#$%&
			. "\x{0028}-\x{002C}" // ()*+,
			. "\x{002F}-\x{0040}" // /0123456789:;<=>?@
			. "\x{005B}-\x{0060}" // [\]^_`
			. "\x{007B}-\x{007F}" // {|}~
			. "\x{0080}-\x{00BF}" // System commands + Misc
			. "\x{02B0}-\x{02FF}" // Spacing Modifier Letters block
			. "\x{2012}-\x{2BFF}" // Misc non-letter symbols
			. "]+/u";
		if(preg_match($pattern, $name)){
			$this->log->error([
				"container" => $container,
				"title" => "Unusual characters detected",
				"message" => "Unusual characters have been detected in your name. Please ensure you have written it correctly.",
			]);
			return false;
		}
		//		$name = str::capitalise_name($name, true, true);
		$name = str::capitalise($name);
		return true;
	}

	/**
	 * Create new user.
	 * Used when external/new user self registers.
	 *
	 * @param array $a
	 *
	 * @return bool|mixed
	 * @throws Exception
	 */
	public function create(array $a)
	{
		extract($a);

		# The hash to send the user back to in case there is an error with the reCAPTCHA
		$hash = [
			"rel_table" => $rel_table,
			"action" => "register",
			"vars" => $vars,
		];

		# This field needs to be re-populated
		unset($hash['vars']['recaptcha_response']);

		# Ensure reCAPTCHA is validated
		if(!$this->validateRecaptcha($vars['recaptcha_response'], "insert_user", $hash)){
			return false;
		}

		# Ensure form is complete
		if(!$this->formComplete(["first_name", "last_name", "email"], $vars)){
			return false;
		}

		if(!$this->cleanUpName($vars['first_name'])){
			return true;
		}

		if(!$this->cleanUpName($vars['last_name'])){
			return true;
		}

		# Ensure the email address is valid
		if(!filter_var($vars['email'], FILTER_VALIDATE_EMAIL)){
			$this->log->error([
				"title" => 'Invalid E-mail Address',
				"message" => "This email address [<code>{$vars['email']}</code>] is invalid. Please ensure you've written the correct address.",
			]);
			return false;
		}

		# Check to see if the user has already registered (based on email alone)
		if($user = $this->getUserFromEmail($vars['email'])){
			// If the user already has an account
			if($user['verified'] && $user['password']){
				//And their account is verified and a password is set up

				$this->log->info([
					"title" => "You have already registered",
					"message" => "You already have an account with {$_ENV['title']}. No need to sign up again, just log in.",
				]);
				$this->hash->set([
					"rel_table" => "user",
					"action" => "login",
					"variables" => [
						"email" => $vars['email'],
						"callback" => $vars['callback'],
					],
				]);
				return false;
			}
			else {
				// If the user has an unverified account
				$this->log->warning([
					"title" => "Signed up but not verified yet",
					"message" => "You have already signed up with {$_ENV['title']}, but your email address has yet to be verified.",
				]);
				$this->hash->set([
					"rel_table" => "user",
					"rel_id" => $user['user_id'],
					"action" => "verification_email_sent",
				]);
				return false;
			}
		}

		# Create a random key for the verification process
		$key = str::uuid();

		# Insert the new user, get the new user_id
		$user_id = $this->sql->insert([
			"table" => 'user',
			"set" => [
				"first_name" => $vars['first_name'],
				"last_name" => $vars['last_name'],
				"email" => $vars['email'],
				"phone" => $vars['phone'],
				"last_role" => "user",
				"2fa_enabled" => ['app' => true, 'email' => false],
				"key" => $key,
			],
		]);

		# Give the user permission to their own account
		$this->permission()->set("user", $user_id, "rud", $user_id);

		# Create the link between the user and the user type
		$this->sql->insert([
			"table" => "user_role",
			"set" => [
				"user_id" => $user_id,
				"rel_table" => "user",
				"rel_id" => $user_id,
			],
		]);

		# Send verification email
		$a['rel_id'] = $user_id;
		$this->sendVerifyEmail($a, true);

		# Direct user to verification sent page
		$this->hash->set([
			"rel_table" => "user",
			"rel_id" => $user_id,
			"action" => "verification_email_sent",
		]);

		return $user_id;
	}

	/**
	 * Given an email address,
	 * returns "verified", "unverified" or bool FALSE
	 * if user has NOT registered before using this email address.
	 *
	 * <code>
	 * if($status = $this->alreadyRegistered($vars['email'])){
	 *    //If the user already has an account
	 *    if($status == "verified"){
	 *        //If the user has a verified account
	 *    } else {
	 *        //If the user has an unverified account
	 *    }
	 * }
	 * </code>
	 *
	 * @param string $email
	 *
	 * @return bool
	 */
	public function alreadyRegistered(string $email): bool
	{
		if(!$user = $this->sql->select([
			"table" => "user",
			"where" => [
				"email" => $email,
			],
			"limit" => 1,
		])){
			//if the user HASN'T already registered
			return false;
		}

		if($user['verified']){
			// If the user has a verified account
			return "verified";
		}
		else {
			// If the user has an unverified account
			return "unverified";
		}
	}

	/**
	 * Sends a verification email.
	 * Method meant to be customer facing.
	 *
	 * @param array $a Needs to include a rel_table/rel_id
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function sendVerificationEmail(array $a): bool
	{
		extract($a);

		$hash = [
			"rel_table" => $rel_table,
			"rel_id" => $rel_id,
			"action" => "verification_email_sent",
		];

		# Ensure reCAPTCHA is validated
		if(!$this->validateRecaptcha($vars['recaptcha_response'], "send_verification_email", $hash)){
			return false;
		}

		if(!$user = $this->sql->select([
			"table" => $rel_table,
			"id" => $rel_id,
		])){
			//if the user cannot be found
			$this->log->error("Cannot find user to send verification email to.");
			return false;
		}

		if($user['verified'] && $user['password']){
			//if the user is already verified
			$this->log->info([
				"title" => "Already verified",
				"message" => "You do not need to verify this email address again. Next time just log in.",
			]);
			$this->hash->set("login");
			return true;
		}

		$variables = [
			"user_id" => $rel_id,
			"first_name" => $user['first_name'],
			"email" => $user['email'],
			"key" => $user['key'],
		];

		$email = new Email();
		$email->template("verify_email", $variables)
			->to([$user['email'] => "{$user['first_name']} {$user['last_name']}"])
			->send();

		$this->log->success([
			"container" => ".card-body",
			"icon" => "envelope",
			"title" => "Verification email sent",
			"message" => "Verification email sent to <code>{$user['email']}</code>.",
		]);

		return true;
	}

	/**
	 * Used by either users with elevated access to (re)send the verification email
	 * to a user, or by the user creation process.
	 *
	 * @param array     $a
	 * @param bool|null $internal
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function sendVerifyEmail(array $a, ?bool $internal = NULL): bool
	{
		extract($a);

		if(!$internal){
			# Only elevated users can send welcome emails
			if(!$this->permission()->get("user")){
				return $this->accessDenied($a);
			}
		}

		if(!$user = $this->info("user", $rel_id)){
			//if the user cannot be found
			throw new Exception("Requested user ID [<code>{$rel_id}</code>] cannot be found.");
		}

		if($user['verified'] && $user['password']){
			//if the user is already verified (and has a password on file)
			throw new Exception("This user has already verified their account and has a password on file. They cannot be sent a verify email.");
		}

		$variables = [
			"user_id" => $rel_id,
			"first_name" => $user['first_name'],
			"email" => $user['email'],
			"key" => $user['key'],
		];

		$email = new Email();
		$email->template("verify_email", $variables)
			->to([$user['email'] => "{$user['name']}"])
			->send();

		# Notify the (elevated) user (if it's NOT internal)
		if(!$internal){
			$this->log->success([
				"icon" => "envelope",
				"title" => "Verify email sent",
				"message" => "Verify email sent to <code>{$user['email']}</code>.",
			]);

			$this->hash->set(-1);
		}

		return true;
	}

	/**
	 * Sends a welcome email.
	 *
	 * @param array     $a Needs to include a rel_table/rel_id
	 * @param bool|null $internal
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function sendWelcomeEmail(array $a): bool
	{
		extract($a);

		# Only elevated users can send welcome emails
		if(!$this->permission()->get($rel_table)){
			return $this->accessDenied($a);
		}

		if(!$user = $this->info($rel_table, $rel_id)){
			//if the user cannot be found
			$this->log->error("Cannot find user to send welcome email to.");
			return false;
		}

		if($user['verified']){
			//if the user is already verified
			$this->log->warning([
				"title" => "Already verified",
				"message" => "This user has already verified their account and cannot be sent a welcome email.",
			]);
			return false;
		}

		$variables = [
			"user_id" => $rel_id,
			"email" => $user['email'],
			"key" => $user['key'],
		];

		$email = new Email();
		$email->template("welcome_email", $variables)
			->to([$user['email'] => "{$user['name']}"])
			->send();

		$this->log->success([
			"icon" => "envelope",
			"title" => "Welcome email sent",
			"message" => "Welcome email sent to <code>{$user['email']}</code>.",
		]);

		$this->hash->set(-1);

		return true;
	}

	public static function getNormalisedAuthenticationFailureMessage(?bool $include_max_failed_login_attempts_narrative = NULL): string
	{
		$html = "Email or password is incorrect. Please try again.";

		if($include_max_failed_login_attempts_narrative){
			$html .= "After " . User::MAX_FAILED_LOGIN_ATTEMPTS . " failed attempts, your account will be locked.";
		}

		return $html;
	}

	public function updateSignature(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$user = $this->info($rel_table, $rel_id);

		# If the user has a password, check it
		if($user['password']){
			# Decrypt the (password) vars
			if(!\App\UI\Form\Form::decryptVars($vars)){
				return false;
			}

			# Check to see if the password is correct, compared to the password on file
			if(!$this->validatePassword($vars['password'], $user['password'])){
				$this->log->error([
					"container" => ".modal-body",
					"title" => "Incorrect credentials",
					"message" => self::getNormalisedAuthenticationFailureMessage(),
				]);
				return false;
			}
		}

		# Use an existing signature ID or create a new one
		$signature_id = $user['signature_id'] ?: str::uuid();

		# Update the user's signature
		$storage = RemoteStorage::create();
		$storage->setData($user['user_id'], $signature_id, $vars['signature'], [
			"content_type" => "image/svg",
			"filename" => "signature.svg",
		]);

		$this->sql->update([
			"table" => $rel_table,
			"set" => [
				"signature_id" => $signature_id,
			],
			"id" => $rel_id,
		]);

		$this->log->success([
			"title" => "Signature saved",
			"message" => "Your signature has been saved.",
		]);

		$this->output->closeModal();

		$this->hash->set([
			"rel_table" => $rel_table,
			"rel_id" => $rel_id,
		]);

		return true;
	}

	public function updateLanguage(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$this->sql->update([
			"table" => $rel_table,
			"set" => [
				"language_id" => $vars['language_id'],
			],
			"id" => $rel_id,
		]);

		$this->log->success([
			"title" => "Language saved",
			"message" => "Your language preference has been saved.
			Any workflow where translations have been enabled will default to your preferred language.",
		]);

		$this->output->closeModal();

		$this->hash->set([
			"rel_table" => $rel_table,
			"rel_id" => $rel_id,
		]);

		return true;
	}

	public function removeSignature(array $a): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$this->sql->update([
			"table" => $rel_table,
			"id" => $rel_id,
			"set" => [
				"signature_id" => NULL,
			],
		]);

		$this->log->success([
			"title" => "Signature removed",
			"message" => "Your signature has been removed.",
		]);

		$this->output->closeModal();

		$this->hash->set([
			"rel_table" => $rel_table,
			"rel_id" => $rel_id,
		]);

		return true;
	}

	public function sendEmailUpdateEmail(array $a, ?bool $internal = NULL): bool
	{
		extract($a);

		if(!$this->permission()->get($rel_table, $rel_id, "u")){
			return $this->accessDenied();
		}

		$user = $this->info($rel_table, $rel_id);

		# Ensure the new email is valid
		if(!filter_var($vars['new_email'], FILTER_VALIDATE_EMAIL)){
			$this->log->error([
				"container" => ".modal-body",
				"reset" => true,
				"title" => 'Invalid E-mail Address',
				"message" => "Your new email address [<code>{$vars['new_email']}</code>] is invalid. Please ensure you've written the correct address.",
			]);
			return false;
		}

		# Ensure the new email is different from the last one
		if($user['email'] == $vars['new_email']){
			$this->log->warning([
				"container" => ".modal-body",
				"reset" => true,
				"title" => "Same as existing email",
				"message" => "If you wish to change your email address, enter the new email address, not your existing one.",
			]);
			return false;
		}

		# Ensure no other account has this address
		if($this->sql->select([
			"table" => "user",
			"where" => [
				"email" => $vars['new_email'],
			],
		])){
			//if this email address is already in use with a different account
			$this->log->warning([
				"container" => ".modal-body",
				"reset" => true,
				"title" => "Email already in use",
				"message" => "This email address is already in use with another account. Account email addresses have to be unique.",
			]);
			return false;
		}

		# No need to check the password if it's an internal call
		if(!$internal){
			# Decrypt the (password) vars
			if(!\App\UI\Form\Form::decryptVars($vars)){
				return false;
			}

			# Check to see if the password is correct, compared to the password on file
			if(!$this->validatePassword($vars['password'], $user['password'])){
				$this->log->error([
					"container" => ".modal-body",
					"title" => "Incorrect credentials",
					"message" => self::getNormalisedAuthenticationFailureMessage(),
				]);
				return false;
			}
		}

		$a['action'] = "post_update_email_emails";
		Process::request($a);

		# Closes the (top-most) modal
		$this->output->closeModal();

		if(!$internal){
			$this->log->success([
				"container" => ".headsup",
				"title" => 'Email update',
				"message" => "
			An email is being prepared to be sent to <code>{$vars['new_email']}</code>
			with a link to verify the email address. Only once the address has been verified
			will it be changed. And once it's changed
			you can start using this new address to log in to {$_ENV['title']}.",
			]);
		}
		else {
			// Internal requests will receive different messaging
			$this->log->success([
				"title" => 'Email update',
				"message" => "
			An email is being prepared to be sent to <code>{$vars['new_email']}</code>
			with a link to verify the email address. Only once the address has been verified
			will it be changed. And once it's changed
			the user can start using this new address.",
			]);
		}

		return true;
	}

	/**
	 * The method that actually sends the two emails about updating an account's email address.
	 * One email will go to the current address, one will go to the new address.
	 *
	 * Can only be accessed via CLI, because no permissions are checked.
	 * Placed separately to improve efficiency, as sending emails can
	 * take several seconds each.
	 *
	 * Expects the $a['vars'] to contain new_email
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws \Exception
	 */
	public function postUpdateEmailEmails(array $a): bool
	{

		# This method can only be run from the command line (via the Process class)
		if(!str::runFromCLI()){
			throw new \Exception("This method can only be accessed from the command line.");
		}

		extract($a);

		if(!$rel_id){
			throw new Exception("No user ID received.");
		}

		if(!$vars['new_email']){
			throw new Exception("No new email address received.");
		}

		$user = $this->info($rel_table, $rel_id);

		# Set the user key
		$key = $this->setKey($user['user_id']);

		$variables = [
			"user_id" => $rel_id,
			"email" => $user['email'],
			"new_email" => $vars['new_email'],
			"checksum" => str::generateChecksum([$vars['new_email'], $key]),
		];

		# Email the current email address warning about the update
		$email = new Email();
		$email->template("update_email_warning", $variables)
			->to([$user['email'] => "{$user['first_name']} {$user['last_name']}"])
			->send();

		# Email the new email with a link to change email
		$email = new Email();
		$email->template("update_email", $variables)
			->to([$vars['new_email'] => "{$user['first_name']} {$user['last_name']}"])
			->send();

		# Inform subscription owner of email sent
		$this->log->success([
			"title" => "Update emails sent",
			"message" => "A notice has been sent to <code>{$user['email']}</code> informing them that a email change request has been received, and a verification request has been sent to <code>{$vars['new_email']}</code> to verify their new address.",
		]);

		return true;
	}

	/**
	 * Given a user ID, will update the account key and return the key.
	 *
	 * @param string $user_id
	 *
	 * @return string
	 */
	private function setKey(string $user_id): string
	{
		# Create a random key
		$key = str::uuid();

		# Store the key for reference
		$this->sql->update([
			"table" => "user",
			"id" => $user_id,
			"set" => [
				"key" => $key,
			],
			"user_id" => false,
			//So that this method can be run from CLI
		]);

		return $key;
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function updateEmail($a): bool
	{
		extract($a);

		if(!$rel_id || !$vars['new_email'] || !$vars['checksum']){
			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => "The email update link is incomplete. Please ensure you are using the entire URL.",
			]);
			return false;
		}

		$user = $this->info($rel_table, $rel_id);

		# Make sure the checksum is valid (aka, the key hasn't expired or the email tampered with)
		if(!str::validateChecksum([$vars['new_email'], $user['key']], $vars['checksum'])){
			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => "The email update link is incorrect or it has expired. Please try again.",
			]);
			return false;
		}

		# Now that email is verified, update the email
		$this->sql->update([
			"table" => $rel_table,
			"id" => $rel_id,
			"set" => [
				"email" => $vars['new_email'],
				"verified" => "NOW()",
			],
			"user_id" => $rel_id,
		]);

		$this->log->success([
			"title" => "Email updated",
			"message" => "Your email address has successfully been updated to <code>{$vars['new_email']}</code>. Please use this new address to log in from now on.",
		]);

		$this->hash->set("home");
		return true;
	}

	/**
	 * Reset password form.
	 * Presented to the user if they wish to reset their password.
	 * If the email address is valid, will send a reset email
	 * from the ResetPassword() method.
	 *
	 *
	 * @param null $a
	 *
	 * @return bool
	 */
	public function resetPassword($a = NULL)
	{
		if(is_array($a))
			extract($a);

		$page = new Page();

		$page->setGrid([
			"row_class" => "justify-content-md-center",
			"row_style" => [
				"height" => "85% !important",
			],
			"html" => [
				"sm" => 4,
				"class" => "fixed-width-column",
				"html" => $this->card()->resetPassword($a),
			],
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * Logs a connection and returns a connection ID
	 * back to the browser, that will be used as both
	 * the CSRF token for AJAX requests and the ID
	 * for any websockets data transfers both ways.
	 *
	 * @param array $a Request context containing the subscription and browser tab IDs.
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function getSessionToken(array $a): bool
	{
		extract($a);

		# Restore a remembered login before navigation and page requests run in parallel.
		$this->isLoggedIn(true);

		# Get the connection ID
		$connection = new Connection();
		$connection_id = $connection->setConnection([
			"fingerprint" => $vars['subscription_id'],
			"tab_id" => $vars['tab_id'],
		]);

		# Bind the token to the browser session data.
		if(!is_array($_SESSION['csrf_tokens'] ?? NULL)){
			$_SESSION['csrf_tokens'] = [];
		}
		$_SESSION['csrf_tokens'][$connection_id] = true;

		# The CSRF token is the connection UUID, return it to the user
		$this->output->setVar("token", $connection_id);

		return true;
	}

	/**
	 * @param $a
	 *
	 * @return bool
	 */
	public function sampler($a)
	{
		extract($a);
		$cron_jobs_count = $this->sql->select([
			"db" => \App\Common\CronJob\RuntimePolicy::DB,
			"count" => true,
			"table" => "cron_job",
		]);
		$this->output->setVar("key", $cron_jobs_count);
		$seconds = rand(4, 7);
		sleep($seconds);
		$this->output->setVar("seconds", $seconds);
		$this->log->success("That took {$seconds}.");
		return true;
	}

	/**
	 * Confirms the reCAPTCHA response with Google,
	 * and returns a score between 0 and 1, or NULL
	 * if no score has been received.
	 *
	 * <code>
	 * array (
	 *    'success' => false,
	 *    'hostname' => 'app.registerofmembers.co.uk',
	 *    'challenge_ts' => '2020-04-22T08:10:13Z',
	 *    'apk_package_name' => NULL,
	 *    'score' => 0.9,
	 *    'action' => 'reset_password',
	 *    'error-codes' => array (
	 *        0 => 'timeout-or-duplicate',
	 *        1 => 'hostname-mismatch',
	 *        2 => 'action-mismatch',
	 *   ),
	 * )
	 * </code>
	 *
	 * @param string $response
	 * @param string $action
	 *
	 * @return float|bool
	 * @throws Exception
	 */
	private function getRecaptchaScore($response, $action)
	{
		if(!$_ENV['recaptcha_key'] || !$_ENV['recaptcha_secret']){
			//if either recaptcha_key or secret has not been assigned
			throw new Exception("The reCAPTCHA key and secret have not been set.");
		}

		$recaptcha = new \ReCaptcha\ReCaptcha($_ENV['recaptcha_secret']);
		$resp = $recaptcha->setExpectedHostname($_SERVER['HTTP_HOST'])
			->setExpectedAction($action)
			->verify($response, $_SERVER['REMOTE_ADDR']);

		$resp_array = $resp->toArray();
		//		$this->log->info(str::pre($resp_array));

		if($resp_array['success']){
			//If the recapcha was a success
			return $resp_array['score'];
		}

		return false;
	}

	/**
	 * Given an email address,
	 * returns a user array
	 * or FALSE if no user has
	 * that email address.
	 *
	 * @param string $email
	 *
	 * @return array|bool
	 * @throws Exception
	 */
	public function getUserFromEmail(string $email)
	{
		return $this->info([
			"rel_table" => "user",
			"where" => [
				"email" => $email,
			],
			"limit" => 1,
		]);
	}

	const GENERIC_RESET_EMAIL_SENT = [
		"container" => ".card-body",
		"icon" => "envelope",
		"title" => "Reset email sent",
		"message" => "If an account exists for the given email, an email will be sent sent with a link to reset the password.
		Please check your inbox. If you cannot find it, ensure you have entered the right email address,
		then please check your spam/junk folder, as it may have ended up there.",
	];

	/**
	 * Send a reset password email.
	 *
	 * @param null $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function sendResetPasswordEmail(array $a): bool
	{
		extract($a);

		if(!$vars['email']){
			$this->log->error([
				"container" => ".card-body",
				"icon" => "envelope",
				"title" => "No email address",
				"message" => "No email address was provided.",
			]);
			return false;
		}

		if(!$user = $this->sql->select([
			"table" => "user",
			"where" => [
				"email" => $vars['email'],
			],
			"limit" => 1,
		])){
			//If the given email address cannot be found.
			$this->log->success(self::GENERIC_RESET_EMAIL_SENT);
			// Send the success message anyway, to avoid giving away which email addresses are registered
			return true;
		}

		if(!$user['verified']){
			$this->log->warning([
				"icon" => "envelope",
				"title" => "Email not verified",
				"message" => "Verify your account first, you should have received a verification email when you signed up.",
			]);
			$this->hash->set([
				"rel_table" => "user",
				"rel_id" => $user['user_id'],
				"action" => "verification_email_sent",
			]);
			return true;
		}

		# Create a random key
		$key = str::uuid();

		# Store the key for reference
		if(!$this->sql->update([
			"table" => "user",
			"id" => $user['user_id'],
			"set" => [
				"key" => $key,
			],
			"user_id" => false,
		])){
			return false;
		}

		$variables = [
			"user_id" => $user['user_id'],
			"email" => $user['email'],
			"key" => $key,
		];

		$email = new Email();
		$email->template("reset_password", $variables)
			->to([$user['email'] => $user['name']])
			->send();

		$this->log->success(self::GENERIC_RESET_EMAIL_SENT);
		return true;
	}


	/**
	 * Checks to see if the user is logged in, or if there is a session user_id variable that can be used
	 *
	 * @param null $silent
	 *
	 * @return int|bool Returns the user_id of the user that's currently logged in or FALSE if user is not logged in
	 * @throws Exception
	 */
	public function isLoggedIn($silent = NULL)
	{
		global $user_id;

		if($user_id){
			return $user_id;
		}

		# If no local variables are stored (session expired), check to see if any cookies are stored
		if($this->loadCookies($silent)){
			return $this->isLoggedIn();
		}
		return false;
	}

	/** Require a login with remembered-cookie recovery; an explicit return route must omit submitted action values. */
	public function requireLogin(?array $return_to = NULL): void
	{
		if(!$this->isLoggedIn(true)){
			throw new AuthenticationRequired($return_to);
		}
	}

	/**
	 * Checks to see if the user *is* a certain role (or one among a range of role).
	 *
	 * @param string|array $a One or many roles to check for
	 *
	 * @return bool|int TRUE if the current user's current role is one of the roles requested
	 * @throws Exception
	 */
	function is($a)
	{
		if(!$this->isLoggedIn()){
			return false;
		}
		global $user_id;
		global $role;

		if(!$user_id || !$role){
			//a user has to be logged in, a role has to be defined, and the user has to exist
			return false;
		}

		$roles_requested = is_array($a) ? $a : [$a];

		# If the current user's current role is in the roles requested
		if(in_array($role, $roles_requested)){
			return true;
		}

		# If the user is being controlled by an admin, they also have admin privileges
		if($admin_user_id = $this->isControlledByAdmin()){
			if(in_array("admin", $roles_requested)){
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the current user's ID, if they're logged in.
	 *
	 * @return string|null
	 */
	public function getId(): ?string
	{
		global $user_id;
		return $user_id;
	}

	/**
	 * Verify credentials before logging user in.
	 *
	 * @param $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	function verifyCredentials(array $a): bool
	{
		extract($a);

		# Decrypt any encrypted variables
		if(!Form::decryptVars($vars)){
			return false;
		}

		# Check to see if the given email address can be found
		if(!$user = $this->sql->select([
			"table" => "user",
			"where" => [
				"email" => $vars['email'],
			],
			"limit" => 1,
		])){
			$this->log->error([
				"log" => !$this->recordFailedSignIn(),
				"closeInSeconds" => 10,
				"container" => ".card-body",
				"title" => 'Invalid credentials',
				"message" => "The email address cannot be found or the password is incorrect.
				If you enter the wrong password " . User::MAX_FAILED_LOGIN_ATTEMPTS . " times, your account will be locked.",
			]);
			return false;
		}

		# Check to see if the account is verified
		if(!$user['verified']){
			//If the user has not verified their account
			$this->log->info([
				"icon" => "envelope-o",
				"title" => 'Email not verified yet',
				"message" => 'Please verify your email address before logging in.',
			]);
			$this->hash->set([
				"rel_table" => $rel_table,
				"rel_id" => $user['user_id'],
				"action" => "verification_email_sent",
			]);
			return false;
		}

		# Check to see if the user has saved a password
		if(!$user['password']){
			//if the user DOESN'T have a password, because they only logged in via SSO

			# Resend verification email
			$this->sendVerifyEmail([
				"rel_table" => $rel_table,
				"rel_id" => $user['user_id'],
			], true);

			# Warn/inform user
			$this->log->warning([
				"container" => ".card-body",
				"title" => "No password on file",
				"message" => "You have verified your email address, but have yet to set up a password.<br>
				An email has been sent to you with a link to complete verification and set up a password.",
			]);

			return false;
		}

		# Check to see if the user has reached the maximum number of failed login attempts
		if($this->tooManyFailedLoginAttempts($user)){
			// If the user has reached the maximum number of failed login attempts
			$this->log->error([
				"log" => !$this->recordFailedSignIn(),
				"container" => ".card-body",
				"title" => 'Account locked',
				"message" => 'You reached the maximum number of failed login attempts.
				Your account has been locked. Please reset your password,
				or contact your subscription administrator to unlock your account.',
			]);

			# Prevent them from trying again
			return false;
		}

		# Check to see if the password is correct, compared to the password on file
		if(!$this->validatePassword($vars['password'], $user['password'])){
			// If the password is incorrect
			$recorded = $this->recordFailedSignIn();

			# Warn user about the failed login attempt
			$this->warnUserAboutFailedLoginAttempt($user);

			$this->addOneMoreFailedLoginAttempt($user);
			if(!$this->tooManyFailedLoginAttempts($user)){

				$this->log->error([
					"log" => !$recorded,
					"container" => ".card-body",
					"title" => 'Invalid credentials',
					"message" => "The email address cannot be found or the password is incorrect.
					If you enter the wrong password " . User::MAX_FAILED_LOGIN_ATTEMPTS . " times, your account will be locked.",
				]);
			}

			else {
				// If the user has reached the maximum number of failed login attempts
				$this->log->error([
					"log" => !$recorded,
					"container" => ".card-body",
					"title" => 'Too many failed login attempts',
					"message" => 'You have reached the maximum number of failed login attempts.
					Your account has been locked. Please reset your password,
					or contact your subscription administrator to unlock your account.',
				]);

			}

			return false;
		}

		# Reset failed login attempts number as the user has successfully logged in
		$this->resetFailedLoginAttempts($user);

		# If the password has expired
		if(User::passwordHasExpired($user)){
			$this->output->modal($this->modal()->editPassword([
				"rel_table" => $rel_table,
				"rel_id" => $user['user_id'],
			]));
			$this->log->warning([
				"container" => "#edit-password .modal-body",
				"title" => "Password expired",
				"message" => "Your current password has expired, please enter a new password. The new password cannot be one that you have used before.",
			]);
			return true;
		}

		# 2FA (if enabled)
		if($user['2fa_enabled'] && $user['password'] && !$user['sso_id']){
			// Users logging in via SSO, do not have to go thru 2FA
			return $this->prepare2FACode($a, $user);
		}

		$this->hash->set($vars['callback'] ?: "home");
		//This prevents callback loops by forcing callback to home if none is set

		# Log the verified user in
		$this->logUserIn($user, $vars['remember']);

		# Update navigation
		Navigation::update($a);

		return true;
	}

	/** Report expected login failures through the application recorder when available. */
	protected function recordFailedSignIn(): bool
	{
		if(!class_exists(\App\AccessViolation\Recorder::class)){
			return false;
		}
		\App\AccessViolation\Recorder::failedLogin();
		return true;
	}

	/** Increment the live counter and report the single transition into a locked account. */
	protected function addOneMoreFailedLoginAttempt(array &$user): void
	{
		global $user_id;
		while(!$this->tooManyFailedLoginAttempts($user)){
			$previous = $user['failed_login_attempts'];
			$next = (int)$previous + 1;
			$write = $this->sql->update([
				"table" => "user",
				"user_id" => $user_id ?: false,
				"where" => [
					"user_id" => $user['user_id'],
					"failed_login_attempts" => $previous,
				],
				"set" => [
					"failed_login_attempts" => $next,
				],
			]);
			if($write['affected_rows']){
				$user['failed_login_attempts'] = $next;
				if($next === self::MAX_FAILED_LOGIN_ATTEMPTS && class_exists(\App\AccessViolation\Recorder::class)){
					\App\AccessViolation\Recorder::locked($user['user_id']);
				}
				return;
			}
			$current = $this->sql->select([
				"table" => "user",
				"columns" => ["failed_login_attempts"],
				"id" => $user['user_id'],
			]);
			if(!$current){
				return;
			}
			$user['failed_login_attempts'] = $current['failed_login_attempts'];
		}
	}

	public function resetFailedLoginAttempts(array &$user): void
	{
		$user['failed_login_attempts'] = 0;

		$this->sql->update([
			"table" => "user",
			"id" => $user['user_id'],
			"set" => [
				"failed_login_attempts" => $user['failed_login_attempts'],
			],
			"user_id" => false,
		]);
	}

	/**
	 * Returns true if the user has reached
	 * and gone beyond the maximum number of
	 * failed login attempts.
	 *
	 * @param array|null $user
	 *
	 * @return bool
	 */
	public function tooManyFailedLoginAttempts(?array $user): bool
	{
		# If no user is passed, return false
		if(!$user){
			return false;
		}

		return $user['failed_login_attempts'] >= self::MAX_FAILED_LOGIN_ATTEMPTS;
	}

	/**
	 * Warn the user about the failed login attempt.
	 * Sends an email to the user's email address,
	 * warning them about the failed login attempt
	 * and the IP address from which the attempt was made.
	 *
	 * @param array $user
	 */
	protected function warnUserAboutFailedLoginAttempt(array $user): void
	{
		$email = new Email();

		$geolocation = new Geolocation();


		$variables = [
			"geolocation" => Geolocation::get($_SERVER['REMOTE_ADDR']),
			"remaining_login_attempts" => self::MAX_FAILED_LOGIN_ATTEMPTS - $user['failed_login_attempts'],
		];

		$email->template("failed_login_attempt", $variables)
			->to($user['email'])
			->send();
	}

	public static function passwordHasExpired(array $user): bool
	{
		# If there is no password expiry date, it cannot expire
		if(!$user['password_expiry']){
			return false;
		}

		# Now
		$now = new \DateTime();

		# Password expiry date
		$dt = new \DateTime($user['password_expiry']);

		# If the date is before now, it has expired
		return $dt < $now;
	}

	/**
	 * Prepare the 2FA code and send it in an email to the user.
	 * Present the user with instructions and a form to enter
	 * the code.
	 *
	 * @param $a
	 * @param $user
	 *
	 * @return bool
	 * @throws Exception
	 */
	protected function prepare2FACode($a, $user): bool
	{
		extract($a);

		# Create the 2FA code
		$code = str::uuid(4);

		# Save the code in the key column
		$this->sql->update([
			"table" => "user",
			"id" => $user['user_id'],
			"set" => [
				"key" => $code,
				"session_id" => session_id(),
			],
			"user_id" => $user['user_id'],
		]);

		# Prepare variables for the template
		$variables = [
			"code" => $code,
		];

		# Prepare the template to place in an email and send
		$email = new Email();
		$email->template("email2FACode", $variables)
			->to([$user['email'] => "{$user['first_name']} {$user['last_name']}"])
			->send();

		# Set up the page with the code form
		$page = new Page();

		$page->setGrid([
			"row_class" => "justify-content-md-center",
			"row_style" => [
				"height" => "85% !important",
			],
			"html" => [
				"sm" => 4,
				"class" => "fixed-width-column my-auto",
				"html" => $this->card()->codeFor2FA($a, $user),
			],
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * Verifies the 2FA code the user has entered.
	 *
	 * @param $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function verify2FACode($a): bool
	{
		extract($a);

		$this->checkVars($a, ["code"]);

		# If no user ID has been provided
		if(!$rel_id){
			throw new Exception("No user ID was provided for the 2FA verification");
		}

		# Remove all characters (including spaces) except A to F and 0 to 9
		$vars['code'] = (string)preg_replace("/[^A-F0-9]/i", '', $vars['code']);

		# Make sure something remains
		if(!$vars['code']){
			throw new Exception("An invalid 2FA verification code was provided.");
		}

		if(!$user = $this->sql->select([
			"table" => "user",
			"id" => $rel_id,
			"where" => [
				"key" => $vars['code'],
			],
			"include_meta" => true,
		])){
			$this->log->error([
				"title" => 'Incorrect key',
				"message" => "The two-factor authentication key you provided was incorrect. Please ensure you have entered the right key.",
			]);
			return false;
		}

		if($user['session_id'] != session_id()){
			$this->log->error([
				"display" => false,
				"title" => 'Session mismatch',
				"message" => "The two-factor authentication key provided by {$user['user_id']} was correct, but the session ID changed from {$user['session_id']} to " . session_id() . ".",
			]);
		}

		if(str::moreThanMinutesSince(15, $user['updated'])){
			//If more than 15 minutes has passed since the user profile was last updated

			$this->log->error([
				"title" => 'Expired key',
				"message" => "The two-factor authentication key you provided has expired. Please log in again.",
			]);

			$this->hash->set([
				"action" => "login",
				"variables" => [
					"email" => $user['email'],
				],
			]);

			return true;
		}

		# At this point the 2FA code has been successfully validated

		$this->hash->set($vars['callback'] ? $vars['callback'] : "home");
		//This prevents callback loops by forcing callback to home if none is set

		# Log the verified user in
		$this->logUserIn($user, $vars['remember']);

		# Update navigation
		Navigation::update($a);

		return true;
	}

	/**
	 * After the credentials of a user have been verified,
	 * logs the user in.
	 *
	 * 1. This means setting the global user_id variable,
	 * 2. storing cookies if the user has asked for it,
	 * 3. and assigning a role to the user.
	 *
	 * @param array     $user
	 * @param bool|null $remember
	 *
	 * @return void
	 * @throws Exception
	 */
	protected function logUserIn(array $user, ?bool $remember = NULL): void
	{
		# Store the user_id both globally and locally
		$_SESSION['user_id'] = $user['user_id'];
		global $user_id;
		$user_id = $_SESSION['user_id'];

		# Stamp the login so it can be revoked by a later sessions_valid_after cut-off (see Request)
		$_SESSION['session_authenticated_at'] = time();

		# Generate the session token
		$session_token = $this->generateSessionToken();

		# Log access
		$this->logAccess($user_id, $session_token);

		# Store cookies if the user has asked for it
		if($remember){
			$this->storeUserAndSessionIdCookies($user_id, $session_token);
		}

		# Assign role
		$this->assignRole($user);
	}

	/**
	 * Assigns a role to a user.
	 * Part of the log in process.
	 *
	 * @param $user
	 *
	 * @return bool
	 * @throws Exception
	 */
	private function assignRole($user): bool
	{
		if($user['last_role']){
			//if the last role variable is set, use it
			$_SESSION['role'] = $user['last_role'];
			global $role;
			$role = $_SESSION['role'];
			return true;
		}

		$roles = $this->sql->select([
			"table" => "user_role",
			"where" => [
				"user_id" => $user['user_id'],
			],
		]);

		if(count($roles) == 1){
			//if they only have one role to play, use it
			return $this->userRole()->performSwitch($user['user_id'], $roles[0]['rel_table']);
		}

		# If the user needs to decide on a role first
		$this->hash->set("home");

		# Set up the modal to allow the user to choose roles
		$this->output->modal($this->modal()->selectRole($user['user_id'], $roles));

		# Remove the hash (as it's been moved to a callback
		$this->hash->unset();

		return true;
	}

	/**
	 * Logs the time the user logged in and keeps a record of the time before that they logged in.
	 *
	 * @param string $user_id
	 * @param string $session_token
	 *
	 * @return void
	 */
	private function logAccess(string $user_id, string $session_token): void
	{
		$this->sql->update([
			"table" => "user",
			"id" => $user_id,
			"set" => [
				"session_id" => hash("sha256", $session_token),
				"last_logged_in" => ["user", "logged_in"],
				"logged_in" => "NOW()",
			],
		]);

		if(!$_SERVER['HTTP_CSRF_TOKEN']){
			return;
		}

		# Update the connection record to include user_id
		$this->sql->update([
			"table" => "connection",
			"set" => [
				"user_id" => $user_id,
				"session_id" => session_id(),
			],
			"id" => $_SERVER['HTTP_CSRF_TOKEN'],
		]);
	}

	/**
	 * Used for first time registrations and when users change address.
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	function verifyEmail(array $a): bool
	{
		extract($a);

		if(!$rel_id || !$vars['key']){
			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => 'Please ensure you have entered the entire verification code.',
			]);
			return false;
		}

		$vars['email'] = str_replace("%40", "@", $vars['email']);
		//hotmail.com will sometimes translate the @ to %40

		# Find the user
		if(!$user = $this->sql->select([
			"table" => $rel_table,
			"id" => $rel_id,
		])){
			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => "Cannot find the user in question.",
			]);
			return false;
		}

		# Check and see if this user has already been verified
		if($user['verified'] && $user['password']){
			//if the user address has already been verified (and password has been set)
			$this->log->warning("This address has already been verified. You don't need to re-verify it. Log in straight away.");
			$this->hash->set([
				"rel_table" => "user",
				"action" => "login",
				"vars" => [
					"email" => $user['email'],
				],
			]);
			return true;
		}

		# Make sure the key matches the ID
		if($user['key'] != $vars['key']){
			/**
			 * If the keys don't match up,
			 * resend the verification email.
			 * Keep in mind that at this point
			 * the user has yet to be verified
			 * and doesn't have a password set:
			 * It's an empty account.
			 */
			$this->sendVerifyEmail([
				"rel_table" => "user",
				"rel_id" => $user['user_id'],
			], true);

			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => "Invalid or expired verification code. A new verification code has been emailed to you.",
			]);
			return false;
		}

		# Verify the user
		$this->sql->update([
			"table" => "user",
			"set" => [
				"verified" => "NOW()",
			],
			"id" => $user['user_id'],
			"user_id" => $user['user_id'],
		]);

		# If an existing user (with an existing password) is verifying a new email address
		if($user['password']){
			$this->log->success("Your new email address has been verified, thanks. From now on, please use <b>{$user['email']}</b> to log in.");
			$this->hash->set([
				"rel_table" => "user",
				"action" => "login",
				"vars" => [
					"email" => $user['email'],
				],
			]);
			return true;
		}

		# The narrative for the new password card
		return $this->newPasswordPage($a, "
			<p>Thank you for verifying your email address.<br/>
			Please enter a new password for your account.</p>
		");
	}

	/**
	 * The form for a new password.
	 * Needs a narrative, which in turn will prevent direct access.
	 *
	 * @param array  $a
	 * @param string $narrative
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function newPasswordPage(array $a, string $narrative): bool
	{
		$page = new Page();

		$page->setGrid([
			"row_class" => "justify-content-md-center",
			"row_style" => [
				"height" => "85% !important",
			],
			"html" => [
				"sm" => 4,
				"class" => "fixed-width-column",
				"html" => $this->card()->newPassword($a, $narrative),
			],
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	public function newPassword(array $a): bool
	{
		extract($a);

		# Ensure both the user ID and the key has been sent
		if(!$rel_id || !$vars['key']){
			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => 'Please ensure you have entered the entire verification code.',
			]);
			return false;
		}

		# Find the user
		if(!$user = $this->sql->select([
			"table" => $rel_table,
			"id" => $rel_id,
			"include_meta" => true,
		])){
			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => "Cannot find the user in question.",
			]);
			return false;
		}

		# Make sure the key matches the ID, and that the key hasn't expired
		if(($user['key'] != $vars['key'])
			|| str::moreThanMinutesSince(15, $user['updated'])){
			$this->log->error([
				"container" => "#ui-view",
				'title' => "Verification failed",
				'message' => "Invalid or expired password reset link. If you still need to reset your password, fill out the reset password form again.",
			]);
			return false;
		}

		return $this->newPasswordPage($a, "Thank you for verifying your account. Please enter a new password.");
	}

	/**
	 * Method used to update existing password.
	 * The same as the update password method,
	 * but checks to make sure the current password
	 * is passed correctly before updating
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function updateExistingPassword(array $a): bool
	{
		extract($a);

		# Passwords will be encrypted
		if(!Form::decryptVars($vars)){
			return false;
		}

		# Get the user
		if(!$user = $this->sql->select([
			"table" => $rel_table,
			"id" => $rel_id,
		])){
			$this->log->error("Cannot find the given user.");
			return false;
		}

		# Ensure the current password is correct
		if(!$this->validatePassword($vars['password'], $user['password'])){
			$this->log->error([
				"container" => "#edit-password .modal-body",
				"title" => "Current password incorrect",
				"message" => "Your current password is incorrect.",
			]);
			return false;
		}

		# If the new password is the same as the old one, reject it
		if($this->validatePassword($vars['new_password'], $user['password'])){
			$this->log->error([
				"container" => "#edit-password .modal-body",
				"title" => "Cannot reuse passwords",
				"message" => "The new password has been used before. You cannot reuse old passwords.",
			]);
			return false;
		}

		# Add the key as it's required in the updatePassword method
		$a['vars']['key'] = $user['key'];

		# Update the password
		if(!$this->updatePassword($a)){
			return false;
		}

		# If the user has the password expiry flag on, reset it to n days from now
		if($user['password_expiry']){
			$this->sql->update([
				"table" => $rel_table,
				"id" => $rel_id,
				"set" => [
					["`{$rel_table}`.`password_expiry` = DATE_ADD( NOW(), INTERVAL " . User::DATE_EXPIRY_LENGTH . " DAY)"],
				],
				"user_id" => $rel_id,
			]);
		}

		# Reset failed login attempts, in case the user was locked out
		$this->user->resetFailedLoginAttempts($user);

		return true;
	}

	/**
	 * Updates a password if:
	 * 1. First time user (no password set)
	 * 2. User gives both current and new password (change password)
	 * 3. User gives password hash and new password (password reset)
	 *
	 * @param array $a
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function updatePassword(array $a): bool
	{
		extract($a);

		# Passwords will be encrypted
		if(!Form::decryptVars($vars)){
			return false;
		}

		# Get the user
		if(!$user = $this->sql->select([
			"table" => $rel_table,
			"id" => $rel_id,
		])){
			$this->log->error("Cannot find the given user.");
			return false;
		}

		# Ensure key is correct
		if($user['key'] != $vars['key']){
			$this->log->error("You can only set the password for your own account.");
			return false;
		}

		if(!$vars['new_password'] || !$vars['repeat_new_password']){
			$this->log->error("Ensure both password fields are filled out.");
			return false;
		}

		if($vars['new_password'] != $vars['repeat_new_password']){
			$this->log->error("Ensure both passwords match.");
			return false;
		}

		# Ensure the new password is long enough
		if(strlen($vars['new_password']) < Field::minimumPasswordLength){
			$this->log->error("Ensure your password is at least " . Field::minimumPasswordLength . " characters long.");
			return false;
		}

		# Ensure the new password has at least one uppercase unicode letter
		if(!preg_match("/\p{Lu}/u", $vars['new_password'])){
			$this->log->error("Ensure your password has at least one uppercase letter.");
			return false;
		}

		# Ensure the new password has at least one lowercase unicode letter
		if(!preg_match("/\p{Ll}/u", $vars['new_password'])){
			$this->log->error("Ensure your password has at least one lowercase letter.");
			return false;
		}

		# Ensure the new password has at least one number
		if(!preg_match("/\p{N}/u", $vars['new_password'])){
			$this->log->error("Ensure your password has at least one number.");
			return false;
		}

		# Ensure the new password has at least one special character
		if(!preg_match("/[^\p{L}\p{N}]/u", $vars['new_password'])){
			$this->log->error("Ensure your password has at least one special character.");
			return false;
		}

		# Hash the password
		$hashed_password = $this->generatePasswordHash($vars['new_password']);

		# Check to see if the password has been used before
		if(in_array($hashed_password, $user['password_history'] ?: [])){
			// If the password has been used before, reject it
			$this->log->error([
				"title" => "Cannot reuse passwords",
				"message" => "The new password has been used before. You cannot reuse old passwords.",
			]);
			return false;
		}

		# Add the new password to the password history
		$user['password_history'][] = $hashed_password;

		# Encrypt and store the new password and update the key
		$this->sql->update([
			"table" => $rel_table,
			"set" => [
				"password" => $hashed_password,
				"password_history" => $user['password_history'],
				"key" => str::uuid(),
				"failed_login_attempts" => 0,
				// Reset failed login attempts, in case the user was locked out
			],
			"id" => $rel_id,
			"user_id" => $rel_id,
		]);

		# Send the user to the login page
		$this->hash->set([
			"rel_table" => "user",
			"action" => "login",
			"vars" => [
				"email" => $email,
				"callback" => $vars['callback'],
			],
		]);

		# But make the switch silent
		$this->hash->silent();

		# Set the message
		$this->log->success([
			"container" => ".card-body",
			"icon" => "lock",
			"title" => "New password saved",
			"message" => "Your new password has been saved. Give it a try!",
		]);

		# Close the edit password modal if it was in use
		if($vars['password']){
			//If the (current) password is included, assume the user edited their password
			$this->output->closeModal("#edit-password");
		}

		# Ask the user to log in before sending them to an (optional) callback
		return $this->login([
			"vars" => [
				"email" => $email,
				"callback" => $vars['callback'],
			],
		]);
	}

	/**
	 * Generate a secure hash for a given password.
	 * Uses the blowfish algorithm.
	 *
	 * @param string $password
	 * @param int    $cost
	 *
	 * @return string|null
	 * @link https://www.php.net/manual/en/function.crypt.php#114060
	 */
	private function generatePasswordHash(string $password, $cost = 11)
	{
		/* To generate the salt, first generate enough random bytes. Because
		 * base64 returns one character for each 6 bits, the we should generate
		 * at least 22*6/8=16.5 bytes, so we generate 17. Then we get the first
		 * 22 base64 characters
		 */
		$salt = substr(base64_encode(openssl_random_pseudo_bytes(17)), 0, 22);
		/* As blowfish takes a salt with the alphabet ./A-Za-z0-9 we have to
		 * replace any '+' in the base64 string with '.'. We don't have to do
		 * anything about the '=', as this only occurs when the b64 string is
		 * padded, which is always after the first 22 characters.
		 */
		$salt = str_replace("+", ".", $salt);
		/* Next, create a string that will be passed to crypt, containing all
		 * of the settings, separated by dollar signs
		 */
		$param = '$' . implode('$', [
				"2y", //select the most secure version of blowfish (>=PHP 5.3.7)
				str_pad($cost, 2, "0", STR_PAD_LEFT), //add the cost in two digits
				$salt, //add the salt
			]);

		//now do the actual hashing
		return crypt($password, $param);
	}

	/**
	 * Check the password against a hash generated by the generate_hash
	 * function.
	 *
	 * @param string $password
	 * @param string $hash
	 *
	 * @return bool
	 * @link https://www.php.net/manual/en/function.crypt.php#114060
	 */
	protected function validatePassword(string $password, string $hash)
	{
		/* Regenerating the with an available hash as the options parameter should
		 * produce the same hash if the same password is passed.
		 */
		return crypt($password, $hash) == $hash;
	}

	/**
	 * Confirmation page that the email verification
	 * email has been sent.
	 *
	 * @param $a
	 *
	 * @return bool
	 */
	public function verificationEmailSent($a)
	{
		extract($a);

		$page = new Page();

		$page->setGrid([
			"row_class" => "justify-content-md-center",
			"row_style" => [
				"height" => "85% !important",
			],
			"html" => [
				"sm" => 4,
				"class" => "fixed-width-column my-auto",
				"html" => $this->card()->verificationEmailSent($a),
			],
		]);

		$this->output->html($page->getHTML());

		return true;
	}

	/**
	 * If no local (session) variables are stored,
	 * meaning, the session expired,
	 * check to see if there are any cookie variables
	 * stored, and if so, revive the session.
	 *
	 * @param null $silent
	 *
	 * @return bool
	 * @throws Exception
	 */
	public function loadCookies($silent = NULL): bool
	{
		# If the cookies are not both present
		if(!$_COOKIE['session_id'] || !$_COOKIE['user_id']){
			return false;
		}

		# Are the cookie values correct?
		if(!$user = $this->sql->select([
			"table" => "user",
			"where" => [
				"session_id" => hash("sha256", $_COOKIE['session_id']),
			],
			"id" => $_COOKIE['user_id'],
		])){
			//if the cookies are no longer valid
			return false;
		}

		# Message to the user returning
		if(!$silent){
			$this->log->info([
				"message" => "Welcome back {$user['first_name']}!",
			]);
		}

		# Repopulate the session variables
		$_SESSION['user_id'] = $user['user_id'];
		$_SESSION['role'] = $user['last_role'];
		$_SESSION['session_authenticated_at'] = time();

		# Repopulate the global variables
		global $user_id;
		global $role;

		$user_id = $user['user_id'];
		$role = $user['last_role'];

		# Create a new token (cycle tokens on each login to prevent session hijacking)
		$session_token = $this->generateSessionToken();

		# Log access
		$this->logAccess($user_id, $session_token);

		# Update the cookies
		$this->storeUserAndSessionIdCookies($user_id, $session_token);

		return true;
	}

	/**
	 * Was generating a secure token, but is now just using the inbuild session ID,
	 * as it is already secure and we can avoid the overhead of generating a separate token.
	 *
	 * ~Generates a secure token for the session ID.~
	 *
	 * @return string
	 * @throws \Random\RandomException
	 */
	protected function generateSessionToken(): string
	{
		return session_id();
		//		return bin2hex(random_bytes(32));
	}

	/**
	 * Stores information about the session to facilitate persistent login.
	 *
	 * Stores the session ID in a cookie, and in the user table.
	 * The next the user accesses the site, the cookie variable will be
	 * compared to the database variable, and if they match, the user will
	 * be given access again. Both the cookie and the database variable will
	 * then be refreshed.
	 *
	 * @param string $user_id
	 * @param string $session_token
	 *
	 * @return bool
	 */
	private function storeUserAndSessionIdCookies(string $user_id, string $session_token): bool
	{
		$this->setCookie("user_id", $user_id);
		$this->setCookie("session_id", $session_token);

		return true;
	}

	/**
	 * "Manual" set cookie function.
	 * Ensures all cookies are set the same.
	 *
	 *  - `Secure` is set to `TRUE`. Indicates that the cookie should
	 * only be transmitted over a secure HTTPS connection from the client
	 *  - `HttpOnly` is set to `TRUE`. When `TRUE` the cookie will be made
	 * accessible only through the HTTP protocol. This means that the cookie
	 * won't be accessible by scripting languages, such as JavaScript.
	 *  - `SameSite` is set to `Strict`. Asserts that a cookie must not
	 * be sent with cross-origin requests, providing some protection
	 * against cross-site request forgery attacks (CSRF).
	 *
	 * @param string    $key
	 * @param string    $val
	 * @param bool|null $remove set to TRUE to remove the cookie.
	 *
	 * @return bool
	 * @link https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Set-Cookie
	 * @link https://www.php.net/manual/en/function.header.php
	 */
	public function setCookie(string $key, string $val, ?bool $remove = NULL): bool
	{
		# Set the expiration date for the cookie
		$expires = strtotime($remove ? "-1 year" : "+30 days");

		# Set the browser cookie
		setcookie($key, $val, [
			'expires' => $expires,
			'path' => '/',
			'domain' => str::getRegisteredDomain(),
			// By setting the domain to the root domain, the cookie will be available on all subdomains, but not on parent domains.
			// For example, if the domain is set to "example.com", the cookie will be available on "www.example.com" and "sub.example.com", but not on "anotherdomain.com".
			'secure' => true,
			'httponly' => true,
			'samesite' => 'Strict',
		]);
		/**
		 * We're using setcookie() instead of header because setcookie() will automatically handle URL encoding
		 * and other edge cases for us, and is generally more reliable for setting cookies.
		 */

		# Set the cookie for this request also (as headers are only sent at the end of the request)
		if($remove){
			// If removing the cookie
			unset($_COOKIE[$key]);
		}
		else {
			// Setting the cookie
			$_COOKIE[$key] = $val;
		}

		return true;
	}

	/**
	 * Checks the current session ID with the user table, to see if
	 * it belongs to a user that is not the current user, and that user
	 * is an admin.
	 *
	 * Assumes the admin has cookies stored.
	 * Cookies are not altered when an admin impersonates a user.
	 *
	 * @return int|bool Returns the user_id of the admin or FALSE if not controlled by an admin.
	 */
	public function isControlledByAdmin()
	{
		# Get the ID of the user (that may or may not be controlled by an admin)
		global $user_id;

		if($admin = $this->sql->select([
			"table" => "user",
			"join" => [[
				"table" => "user_role",
				"on" => "user_id",
				"where" => [
					"rel_table" => "admin",
				],
			]],
			"where" => [
				"session_id" => hash("sha256", session_id()),
				["user_id", "<>", $user_id],
			],
			"limit" => 1,
		])){
			if($admin['user_id'] == ($_COOKIE['user_id'] ?? NULL)
				&& !empty($_COOKIE['session_id'])
				&& hash_equals($admin['session_id'], hash("sha256", $_COOKIE['session_id']))){
				return $admin['user_id'];
			}
		}

		return false;
	}

	/**
	 * Checks to see whether the user is logged in or not.
	 * If not logged in, assumes they need to log in before accessing the resource.
	 * If logged in, assumes they do not have access to the resource.
	 *
	 * Should only be used as a last resort if the user is logged in.
	 *
	 * @param array|null $a The current URL for the callback
	 *
	 * @return bool Returns FALSE to ensure the JS recipients understand what's going on.
	 */
	public function accessDenied(?array $a = NULL, ?string $message = NULL): bool
	{
		global $user_id;

		# If no specific message is provided, see if a global one exists
		if(!$message){
			global $access_denied_message;
			$message = $access_denied_message;
		}

		$violation_recorder = class_exists(\App\AccessViolation\Recorder::class);
		if($violation_recorder){
			\App\AccessViolation\Recorder::denied($a);
		}

		if($user_id){
			//if a user is logged in, and is trying to perform an action they do not have access to
			$this->log->error([
				"log" => !$violation_recorder,
				"title" => "Access violation",
				"message" => "{$message} If you believe you should have access, please notify the administrators.",
				"trace" => str::backtrace(true, false),
			]);

			return false;
		}

		return $this->loginRequired($a);
	}

	/** Show the shared missing-login warning and retain the requested route for return after login. */
	public function loginRequired(?array $a = NULL): bool
	{
		$this->log->warning(AuthenticationRequired::ALERT);

		$this->hash->set([
			"rel_table" => "user",
			"action" => "login",
			"vars" => [
				"callback" => str::generate_uri($a, true),
			],
		]);

		return false;
	}


	public function getOptions(array $a): bool
	{
		extract($a);

		if(!$this->is("admin")){
			//Only admins have access
			return $this->accessDenied();
		}

		if(!$vars['term']){
			return false;
		}

		$this->generateOptions($vars['term']);

		return true;
	}

	/**
	 * Generates search results for a user dropdown.
	 *
	 * Available for other classes to use also,
	 * but because it expects a string, will not be directly
	 * accessible from the outside.
	 *
	 * <code>
	 * $this->user->generateOptions($vars['term']);
	 * </code>
	 *
	 * @param string|null $term
	 *
	 * @throws Exception
	 */
	public function generateOptions(?string $term): void
	{
		if($term){
			$term = preg_replace("/[^a-z0-9-'. ]/i", "", $term);
			$or = [
				["first_name", "LIKE", "%{$term}%"],
				["last_name", "LIKE", "%{$term}%"],
				["email", "LIKE", "%{$term}%"],
			];
		}

		$results = $this->info([
			"rel_table" => "user",
			"or" => $or,
			"order_by" => [
				"first_name" => "ASC",
				"last_name" => "ASC",
			],
		]);

		if($results){
			foreach($results as $row){
				$html = "{$row['full_name']} <smallest>{$row['email']}</smallest>";
				$users[] = [
					"id" => $row['user_id'],
					"data" => [
						"html" => $html,
					],
					"text" => strip_tags($html),
				];
			}
		}
		else {
			$users = [];
		}

		$this->output->setVar("results", $users);
	}

	public function impersonate(array $a): bool
	{
		extract($a);

		if(!$this->is("admin")){
			//Only admins have access
			return $this->accessDenied();
		}

		if(!$user = $this->sql->select([
			"table" => "user",
			"id" => $rel_id,
		])){
			$this->log->error("Cannot find the given user.");
			return false;
		}

		global $user_id;
		if($user_id == $user['user_id']){
			$this->log->warning("You are already logged in as {$user['first_name']} {$user['last_name']}.");
			return false;
		}

		global $subscription_id;
		$subscription_id = NULL;
		$_COOKIE['subscription_id'] = NULL;
		$this->setCookie("subscription_id", "", true);

		$this->logUserIn($user, false);

		Navigation::update($a);

		$this->log->success("You are now logged in as {$user['first_name']} {$user['last_name']}.");

		$this->hash->set("home");

		return true;
	}

	public static function get2FaMethod(?array $user): ?string
	{
		if(!$user){
			return NULL;
		}

		if(!$user['2fa_enabled']){
			return NULL;
		}

		if($user['2fa_enabled']['app']){
			return "app";
		}

		if($user['2fa_enabled']['email']){
			return "email";
		}

		return NULL;
	}
}
