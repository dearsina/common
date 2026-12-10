<?php


namespace App\Common\Email;

use App\Common\EmailWrapper\EmailWrapper;
use App\Common\Exception\BadRequest;
use App\Common\Log;
use App\Common\OAuth2\OAuth2Handler;
use App\Common\Prototype;
use App\Common\SQL\Info\Info;
use App\Common\str;
use App\Subscription\SubscriptionHandler;
use App\SubscriptionEmail\SubscriptionEmail;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\Mime\Part\DataPart;

/**
 * Class Email
 * A wrapper for the Symfony Mime Email class, sent with Symfony Mailer.
 * @package App\Common
 */
class Email extends Prototype {
	/**
	 * New-line symbol to use in text emails.
	 */
	const CRLF = "\n";

	/**
	 * The maximum number of times to try sending an email
	 * before giving up.
	 */
	const MAX_TRIES = 5;

	/**
	 * Contains the Symfony email message
	 * @var MimeEmail
	 */
	public $envelope;

	/**
	 * @var bool
	 */
	private ?bool $silent = NULL;

	/**
	 * Contains the format.
	 *
	 * @var array
	 */
	private ?array $format = NULL;
	private ?array $oauth_token = NULL;

	/**
	 * Any custom headers.
	 *
	 * @var array|null
	 */
	private ?array $headers = NULL;
	/**
	 * The subject string
	 * @var string
	 */
	private ?string $subject = NULL;
	private ?string $htmlBody = NULL;
	private ?string $textBody = NULL;
	private ?array $attachments = NULL;
	/**
	 * Will contain an array of
	 * email => name pairs of
	 * email addresses.
	 *
	 * @var array
	 */
	private array $to = [];
	private ?array $cc = [];
	private ?array $bcc = [];

	/**
	 * Contains the error message,
	 * if one was picked up when attempting
	 * to send the email.
	 *
	 * @var string|null
	 */
	private ?string $error_message;

	/**
	 * If custom SMTP transport settings are required.
	 *
	 * @var array|null
	 */
	protected ?array $smtp_transport_settings = NULL;

	/**
	 * Whether this email is sent through its own (subscription) SMTP server.
	 * Emails without one are sent from the system mailbox, using its OAuth token.
	 *
	 * @var bool
	 */
	private bool $has_custom_smtp = false;

	/**
	 * Email constructor.
	 *
	 * @param array|null $subscription_email
	 *
	 * @throws \Exception
	 */
	public function __construct(?array $subscription_email = NULL)
	{
		# Create the envelope that will contain the email metadata and message
		$this->envelope = new MimeEmail();

		# If an OAuth2 token has been passed and can be loaded, load it
		if($subscription_email['oauth_token_id']){
			$this->oauth_token = $this->info("oauth_token", $subscription_email['oauth_token_id']);
			// We're still going to load the message as a fallback
		}

		# If we have custom SMTP settings, set them
		else if($subscription_email['smtp_host']){
			$this->setSmtpTransportSettings([
				"email_smtp_encryption" => $subscription_email['smtp_encryption'],
				"email_smtp_host" => $subscription_email['smtp_host'],
				"email_smtp_port" => $subscription_email['smtp_port'],
				"email_username" => $subscription_email['smtp_username'] ?: $subscription_email['email'],
				"disable_certificate_verification" => $subscription_email['disable_certificate_verification'],
				"email_password" => SubscriptionEmail::decryptPassword($subscription_email['smtp_password']),
			]);
			$this->has_custom_smtp = true;
		}

		else {
			# Set a unique message ID (this only applies if *we* are sending the email)
			$headers = $this->envelope->getHeaders();
			$headers->addIdHeader('Message-ID', str::uuid() . "@" . str::getRegisteredDomain());
			// To avoid the "-0.001	MSGID_FROM_MTA_HEADER	Message-Id was added by a relay" error from SpamAssassin
		}

		# Set the From address
		$this->setFrom($subscription_email);
		// Will vary if there is an oAuth token

		# Fix the message ID for all other emails too
		if(!$this->envelope->getHeaders()->has('Message-ID')){
			$this->envelope->getHeaders()->addIdHeader('Message-ID', $this->envelope->generateMessageId());
		}
		// Symfony otherwise generates a new one every time the message is rendered, so the stored copy wouldn't match the sent one

		# Set the default email format (include the OAuth token if one is set)
		$this->format = array_merge(
			EmailWrapper::$defaults,
			["oauth_token" => $this->oauth_token]);
	}

	/**
	 * @param array|null $subscription_email
	 *
	 * @return array Returns an array of email and name
	 * @throws BadRequest
	 */
	public static function getFrom(?array $subscription_email, ?bool $include_provider_error = NULL): array
	{
		# If no subscription email has been passed
		if(!$subscription_email){
			# Return the system email and name
			return[$_ENV['email_username'], $_ENV['email_name']];
		}

		# Otherwise, load the subscription
		$subscription = new SubscriptionHandler($subscription_email['subscription_id']);

		if($subscription_email['oauth_token_id']){
			if($oauth_token = Info::getInstance()->getInfo("oauth_token", $subscription_email['oauth_token_id'])){
				try {
					# Load the email sending provider
					$class = OAuth2Handler::getProviderClass($oauth_token['provider']);
					$provider = new $class($oauth_token);
					if(!$from_email = $provider->getEmailAddress()){
						// If we can't get the email, it's most probably because there was an OAuth error
						$provider_error = "There was an issue authenticating with ".OAuth2Handler::getProviderTitle($oauth_token['provider'])." for the <code>{$subscription_email['email']}</code> address. This will impede the sending of the email from that address. Please address immediately.";
					}
				}

				catch(\Exception $e){
					$provider_error = "There was an issue authenticating with ".OAuth2Handler::getProviderTitle($oauth_token['provider'])." for the <code>{$subscription_email['email']}</code> address. This will impede the sending of the email from that address. Please address immediately.";
					if($error_message = $e->getMessage()){
						$provider_error .= "<br><br><code class=\"smallest\">{$error_message}</code>";
					}
				}
			}

			$from_email = $from_email ?: $subscription_email['email'];
			// If the email address can't be loaded, use the subscription email address

			if($include_provider_error){
				return [$from_email, $subscription->getCompany("name"), $provider_error];
			}

			# Set the From address to be the provider email address + the company name
			return [$from_email, $subscription->getCompany("name")];
		}

		else if($subscription_email['smtp_from']){
			# Set the From address to be the custom SMTP from address
			return [$subscription_email['email'], $subscription_email['smtp_from']];
		}

		# Otherwise, if it's a regular email
		else {
			# Set the From address to be the subscription email address + the company name
			return [$subscription_email['email'], $subscription->getCompany("name")];
		}
	}

	protected function setFrom(?array $subscription_email = NULL): void
	{
		[$from_email, $from_name] = Email::getFrom($subscription_email);
		$this->envelope->from(self::address($from_email, $from_name));
	}

	/**
	 * Converts an email/name pair into a Symfony address.
	 * Names that are just the email address repeated are dropped.
	 *
	 * @param string      $email
	 * @param string|null $name
	 *
	 * @return Address
	 */
	protected static function address(string $email, ?string $name = NULL): Address
	{
		return new Address($email, $name && $name != $email ? $name : '');
	}

	/**
	 * Returns the entire underlying Symfony Email object.
	 *
	 * @return MimeEmail
	 */
	public function getEnvelope(): MimeEmail
	{
		return $this->envelope;
	}

	/**
	 * Returns the From address(es) as email => name pairs.
	 * Not to be confused with the static getFrom(),
	 * which works out who the sender should be.
	 *
	 * @return array
	 */
	public function getFromAddresses(): array
	{
		foreach($this->envelope->getFrom() as $address){
			$addresses[$address->getAddress()] = $address->getName() ?: $address->getAddress();
		}

		return $addresses ?? [];
	}

	/**
	 * Returns the entire message in MIME format, Bcc header included.
	 * Symfony leaves the Bcc header out of its own toString(),
	 * but providers that send the raw message (Gmail) need it,
	 * and it's kept in the stored copies of the message.
	 *
	 * @return string
	 */
	public function toString(): string
	{
		$headers = $this->envelope->getPreparedHeaders();

		if($bcc = $this->envelope->getBcc()){
			$headers->addMailboxListHeader('Bcc', $bcc);
		}

		return $headers->toString() . $this->envelope->getBody()->toString();
	}

	public function format(?array $format = NULL): object
	{
		# Set the email format
		$this->format = $format ?: EmailWrapper::$defaults;

		return $this;
	}

	/**
	 * @param string $from
	 *
	 * @return $this
	 */
	public function from(string $from): object
	{
		$this->envelope->from(self::address($_ENV['email_username'], $_ENV['email_name']));

		return $this;
	}

	/**
	 * The reply to is useful so that replies to emails sent on behalf of our clients
	 * gets sent directly back to our clients.
	 *
	 * @param string|null $email
	 * @param string|null $name
	 *
	 * @return $this
	 */
	public function replyTo(?string $email, ?string $name = NULL): object
	{
		# Ensure an email address is included
		if(!$email){
			//We don't check for validity because it seems to error?
			return $this;
		}

		$this->envelope->replyTo(self::address($email, $name));

		return $this;
	}

	/**
	 * By passing a template name and an array of variables,
	 * populate both the subject and the message body
	 * with a populated template.
	 *
	 * @param string     $template_name
	 * @param array|null $variables The entire email_template table row
	 *
	 * @return $this|object
	 * @throws \Exception
	 */
	public function template(string $template_name, ?array $variables = NULL): object
	{
		# Get the right template factory (App, failing that, Common)
		$template_factory_class = str::findClass("Template");

		# Set up the factory
		$template_factory = new $template_factory_class($variables);

		# Set the template
		$template_factory->setTemplate($template_name);

		# Get (and set) the subject
		if(!$this->subject($template_factory->generateSubject())){
			throw new \Exception("No subject generated using the {$template_name} template.");
		}

		# Add the (potential) oauth_token and SMTP transport settings to the format variables
		$this->format['oauth_token'] = $this->oauth_token;
		$this->format['smtp_transport_settings'] = $this->smtp_transport_settings;

		# Get (and set) the message
		if(!$this->message($template_factory->generateMessage($this->format))){
			throw new \Exception("No message generated using the {$template_name} template.");
		}

		return $this;
	}

	/**
	 * Set the subject
	 *
	 * @param string $subject
	 *
	 * @return $this|bool
	 * @throws \Exception
	 */
	public function subject(string $subject, ?bool $isDraft = false): object
	{
		if(!$subject){
			throw new \Exception("An email was attempted sent without a subject line.");
		}

		# Set the subject line for the message
		$this->envelope->subject($subject);

		# Set the subject class variable
		$this->subject = $subject;

		return $this;
	}

	public function getSubject(): ?string
	{
		return $this->subject;
	}

	public function getHtmlBody(): ?string
	{
		return $this->htmlBody;
	}

	public function getTo(): array
	{
		return $this->to;
	}

	public function getCc(): ?array
	{
		return $this->cc;
	}

	public function getBcc(): ?array
	{
		return $this->bcc;
	}

	/**
	 * Set the message
	 *
	 * @param string $message
	 *
	 * @return $this|bool
	 * @throws \Exception
	 * @throws \Exception
	 */
	public function message(string $message, ?bool $isDraft = false): object
	{
        if ($isDraft && !$message) {
            return $this;
        }

		if(!$message){
			throw new \Exception("An email was attempted sent without a message body.");
		}

		$message = $this->removeHTMLComments($message);

		# Convert images to CIDs
		$message = $this->convertImages($message);

		# Set the HTML body
		$this->envelope->html($message, 'utf-8');

		# Create and set the text version
		$this->envelope->text($this->generateTextVersion($message), 'utf-8');

		$this->htmlBody = $message;
		$this->textBody = $this->generateTextVersion($message);

		return $this;
	}

	/**
	 * Given a fully formatted HTML email,
	 * returns the text version of the body tag (only).
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	private function generateTextVersion(string $html): string
	{
		$html = preg_replace('/<head>(.*)<\/head>/Uis', '', $html);
		$text = str_replace(["<br>", "<br/>", "<p>", "</p>"], self::CRLF, strip_tags($html, '<br><br/><p>'));
		return $text;
	}

	/**
	 * Strips away HTML comments from the final output so that the
	 * HTML header and footer sections can be richly commented on.
	 * Details on the modifiers:
	 *  - `U` makes it un-greedy and so goes only to the first close comment.
	 *  - `i` makes it case insensitive (Not sure why this is needed here).
	 *  - `s` means that newlines are allowed inside the comments too.
	 *
	 * Excludes [if] comment hacks.
	 *
	 * @param $message
	 *
	 * @return string
	 * @link https://stackoverflow.com/a/3235781/429071
	 */
	private function removeHTMLComments($message): string
	{
		return preg_replace('/<!--([^\[].*)-->/Uis', '', $message);
	}

	/**
	 * Given a complete HTML body message,
	 * extracts and converts both local
	 * and external image links, and
	 * embedded base64 images to CIDs.
	 * Assumes the img tags are in a
	 * `<img src="" [...]>` format.
	 *
	 * @param string $message
	 *
	 * @return string
	 */
	private function convertImages(string $message): string
	{
		# Magic to translate linked images to CID (inline) images.
		$pattern = /** @lang PhpRegExp */
			"/(<img[^>]+src=\"([^\"]+)\"([^>]+)>)/";

		$message = preg_replace_callback($pattern, function($img_tag){
			//for each image link
			$image_path = $img_tag[2];

			# Already embedded image
			if(str_starts_with($image_path, "cid:")){
				//If this image has already been converted to a CID, skip it
                return "<img src=\"{$image_path}\" {$img_tag[3]}>";
			}

			# Local file
			if(substr($image_path, 0, 1) == "/"){
				//If this is a local file
				$image_file = DataPart::fromPath($image_path);
			}

			# Base64 image data
			else if(preg_match("/data:([a-z]+\/[a-z]+);base64,(.*)/i", $image_path, $image_data)){
				//Image path is base64 image data

				$content_type = $image_data[1];
				[$type, $ext] = explode("/", $content_type);

				$base64 = $image_data[2];
				$filename = str::id("image") . ".{$ext}";

				$image_file = new DataPart(base64_decode($base64), $filename, $content_type);
			}

			# External file
			else {
				//if this is an external file (even if it's hosted locally)

				/**
				 * Confusingly, the image path that we get from Azure contains spaces
				 * and &quot; instead of quotes. We need to replace these with their
				 * URL encoded equivalents, and in the case of the quotes, replace
				 * them with actual quotes for it to work in emails.
				 */
				$image_path = str_replace(" ", "%20", $image_path);
				$image_path = str_replace("&quot;", '"', $image_path);

				# Get the image content
				if(!$data = @file_get_contents($image_path)){
					Log::getInstance()->error([
						"title" => "Email image inaccessible",
						"message" => "An image in the email template with the source link <code>{$image_path}</code> could not be accessed. The email was still sent, but without the image.",
					]);
					// As we're inside a massive preg replace callback, we can't use $this
					return "";
				}

				# Get the filename
				$filename = explode("?", basename($image_path))[0];

				# Get the mime type
				$finfo = new \finfo(FILEINFO_MIME_TYPE);
				$mime_type = $finfo->buffer($data);

				# Create image file
				$image_file = new DataPart($data, $filename, $mime_type);
			}

			# Create a CID
			$cid = $this->embed($image_file);

			# Return the img tag with the CID instead of the file reference
			return "<img src=\"{$cid}\" {$img_tag[3]}>";
		}, $message);

		# Hack to ensure that base64 embedded photos are converted to CIDs so that Gmail will display them
		$pattern = /** @lang PhpRegExp */
			'/<img[^>]+src="data:([^;]+);base64,([^"]+)">/m';

		if(preg_match_all($pattern, $message, $matches)){
			//if there are embedded images
			foreach($matches[2] as $id => $base64){
				//for each base64 encoded image

				# The image content (converted from base64)
				$data = base64_decode($base64);

				# (Random) filename
				$filename = "img_" . rand();

				# Mime type
				$mime_type = $matches[1][$id];

				# Create image file
				$image_file = new DataPart($data, $filename, $mime_type);

				# Create a CID
				$cid = $this->embed($image_file);

				# Replace the entire src tag with the CID
				$message = str_replace("data:{$matches[1][$id]};base64,{$base64}", $cid, $message);
			}
		}

		return $message;
	}

	/**
	 * Embeds an image inline in the message,
	 * and returns the CID to reference it by.
	 *
	 * @param DataPart $image
	 *
	 * @return string
	 */
	private function embed(DataPart $image): string
	{
		$this->envelope->addPart($image->asInline());

		return "cid:{$image->getContentId()}";
	}

	public function headers(?array $a = NULL): object
	{
		$this->headers = $a;

		return $this;
	}

	public function getHeaders(): ?array
	{
		return $this->headers;
	}

	public function getAttachments(): ?array
	{
		return $this->attachments;
	}

	/**
	 * Can be a string to a path, or an array of paths,
	 * or an array of `path` and `filename` key/value pairs.
	 *
	 * @param array|string|null $a
	 *
	 * @return $this
	 */
	public function attachments($a = NULL): object
	{
		if(!$a){
			return $this;
		}

		if(is_string($a)){
			$attachments[] = [
				"path" => $a,
				"filename" => pathinfo($a)['basename'],
			];
		}

		if(str::isAssociativeArray($a)){
			$attachments[] = $a;
		}

		if(str::isNumericArray($a)){
			$attachments = $a;
		}

		foreach($attachments as $attachment){

			$this->envelope->attachFromPath($attachment['path'], $attachment['filename']);
		}

		$this->attachments = $attachments;

		return $this;
	}

	/**
	 * @param        $recipient
	 * @param string $type
	 *
	 * @return object
	 * @throws \Exception
	 */
	private function recipient($recipient, string $type = "to"): object
	{
		# If it's just an email address string
		if(is_string($recipient) && !empty($recipient)){
			// Convert it to a numeric array
			$recipient = [[$recipient => $recipient]];
		}

		# If it's a single email => name key-value
		if(str::isAssociativeArray($recipient)){
			// Convert it to a numeric array
			$recipient = [$recipient];
		}

		# Ensure there are recipients
		if(!$recipient){
			// If there are no recipients
			if($type == "to"){
				// Emails *must* have at least a single to-recipient
				throw new \Exception("An email was attempted sent without a recipient.");
			}

			# If there is no CC/BCC, no worries
			return $this;
		}

		# Go through all the email addresses
		foreach($recipient as $t){
			# If the entire row is just a string
			if(is_string($t)){
				$recipients[$t] = $t;
				continue;
			}

			# If the row is both email and name
			foreach($t as $email => $name){
				$recipients[$email] = $name;
			}
		}

		$addresses = array_map(self::address(...), array_keys($recipients), $recipients);
		$this->envelope->{$type}(...$addresses);
		$this->{$type} = $recipients;

		return $this;
	}

	/**
	 * Set the TO recipients, in one of the following formats:
	 * - Just a single email address
	 * - An array of email addresses
	 * - An array where the *key* is the email address, and the value is the name
	 *
	 * @param array|string $to
	 *
	 * @return $this
	 * @throws \Exception
	 */
	public function to($to): object
	{
		return $this->recipient($to, "to");
	}

	/**
	 * Set the CC recipients
	 *
	 * @param array|string $cc
	 *
	 * @return $this
	 */
	public function cc($cc): object
	{
		return $this->recipient($cc, "cc");
	}

	/**
	 * Set the BCC recipients
	 *
	 * @param array|string $bcc
	 *
	 * @return $this
	 */
	public function bcc($bcc): object
	{
		return $this->recipient($bcc, "bcc");
	}

	public function silent()
	{
		$this->silent = true;
	}

	/**
	 * All the email data can be sent
	 * in the send method as an array
	 * also.
	 *
	 * @param null $a
	 *
	 * @return bool Whether the email was sent successfully
	 * @throws BadRequest
	 */
	public function send($a = NULL): bool
	{
		if(is_array($a)){
			foreach($a as $key => $val){
				$this->{$key}($val);
			}
		}

		# Ensure no emails are sent from the dev environment
		if(str::isDev()){
			Log::getInstance()->warning([
				"icon" => "ban",
				"title" => "Email not sent",
				"message" => "Emails will not be sent from the development environment [{$_SERVER['SERVER_ADDR']}].",
			]);
			if($to = $this->envelope->getTo()){
				Log::getInstance()->info([
					"title" => "TO",
					"message" => "<pre>".json_encode($to, JSON_PRETTY_PRINT)."</pre>",
				]);
			}
			if($cc = $this->envelope->getCc()){
				Log::getInstance()->info([
					"title" => "CC",
					"message" => "<pre>".json_encode($cc, JSON_PRETTY_PRINT)."</pre>",
				]);
			}
			if($bcc = $this->envelope->getBcc()){
				Log::getInstance()->info([
					"title" => "BCC",
					"message" => "<pre>".json_encode($bcc, JSON_PRETTY_PRINT)."</pre>",
				]);
			}

			Log::getInstance()->info([
				"icon" => "email",
				"title" => $this->envelope->getSubject(),
				"message" => $this->envelope->getHtmlBody(),
			]);
			return true;
		}

		# If we're attempting to send from an external Exchange server
		if($this->oauth_token){
			# Load the email sending provider
			$class = OAuth2Handler::getProviderClass($this->oauth_token['provider']);
			$provider = new $class($this->oauth_token);

			# Attempt to send the email
			if($provider->sendEmail($this)){
				// If the email is sent, our job is done
				return true;
			}
			// If that didn't work, send it from the system mailbox below
		}

		# Emails without their own SMTP server are sent from the system mailbox (OAuth), never via platform SMTP
		if(!$this->has_custom_smtp){
			return $this->systemMailboxSender();
		}

		# Attempt to send the message through the custom SMTP server
		return $this->sender(1);
	}

	/**
	 * Sends an email that has no SMTP server of its own: the platform's
	 * emails, and subscription emails whose own OAuth sending failed.
	 * Child classes can override this to add tracking or fallbacks.
	 *
	 * @return bool Whether the email was sent successfully
	 */
	protected function systemMailboxSender(): bool
	{
		if($this->sendViaSystemMailbox()){
			return true;
		}

		# Don't notify the admins from here: the admin notification is itself sent from the system mailbox
		Log::getInstance()->error([
			"display" => false,
			"title" => "Unable to send email",
			"message" => "The system mailbox could not send the email with the subject line {$this->envelope->getSubject()}.",
		]);

		$this->setErrorMessage("The system mailbox could not send the email.");

		return false;
	}

	/**
	 * Sends the email from the system mailbox, using its OAuth token.
	 * System mailboxes without an OAuth token are skipped.
	 *
	 * @return array|null The system mailbox the email was sent from, or NULL if it could not be sent.
	 */
	protected function sendViaSystemMailbox(): ?array
	{
		# Always get fresh rows, so that a refreshed OAuth token is never stale
		if(!$system_mailboxes = $this->info("system_mailbox", NULL, true)){
			Log::getInstance()->error([
				"display" => false,
				"title" => "No system mailbox",
				"message" => "No system mailbox has been set up, so platform emails cannot be sent.",
			]);
			return NULL;
		}

		foreach($system_mailboxes as $system_mailbox){
			if(!$provider_name = $system_mailbox['oauth_token']['provider'] ?? NULL){
				continue;
			}

			try {
				# Load the email sending provider
				$class = OAuth2Handler::getProviderClass($provider_name);
				$provider = new $class($system_mailbox['oauth_token']);

				if($provider->sendEmail($this)){
					return $system_mailbox;
				}
			}

			catch(\Throwable $e) {
				Log::getInstance()->error([
					"display" => false,
					"title" => "System mailbox error",
					"message" => "The {$system_mailbox['email']} system mailbox could not send an email: {$e->getMessage()}",
				]);
			}
		}

		return NULL;
	}


	/**
	 * Store the envelope locally for analysis purposes.
	 *
	 * @return void
	 */
	private function storeEnvelopeLocally(): void
	{
		# Create a unique filename
		$filename = "too-big-".str::uuid() . ".eml";

		# Store the envelope locally
		file_put_contents("{$_ENV['tmp_dir']}{$filename}", $this->envelope->toString());
	}

	/**
	 * Sends the actual email. Separated out
	 * so that it can be called recursively
	 * if the first attempt fails.
	 *
	 * @param int $tries
	 *
	 * @return bool Whether the email was sent successfully
	 */
	protected function sender(int $tries): bool
	{
		# Reuse the mailer if it has already been initiated
		global $mailer;

		if(!$mailer || $tries > 1){
			// If the mailer doesn't exist yet, or if we're on our second or third tries

			# Get a (new) SMTP mailer
			$mailer = $this->getSmtpMailer();
		}

		try {
			# Send the email
			@$this->sendWith($mailer);
			// Supress warnings
		}

		catch(\Exception $e) {
			# Expected response code 250 but got code "554", with message "554 5.2.270 MapiExceptionMaxSubmissionExceeded; Message size exceeds maximum size limit.
			if($e->getCode() == 554 && strpos($e->getMessage(), "554 5.2.270") !== false){
				# Collect recipients
				$recipients = array_filter(array_merge($this->getTo() ?:[], $this->getCc()?:[], $this->getBcc()?:[]));

				\App\Email\Email::notifyAdmins([
					"subject" => "544 5.2.270 Message size exceeds maximum size limit email error",
					"body" => "Got the following {$e->getCode()} error, after trying " . str::pluralise_if($tries, "time", true) . ": {$e->getMessage()}.<br><br>
					The message subject was: {$this->envelope->getSubject()}<br>
					The message ".str::pluralise_if($recipients, "recipient", true)." ".str::isAre($recipients, true).": ".implode(", ", $recipients)."<br>
					The message will not be attempted re-sent, because the issue was with the sender.",
					"backtrace" => str::backtrace(true, false),
				]);

				# Store envelope locally
				$this->storeEnvelopeLocally();

				# Don't try again
				$tries = self::MAX_TRIES;
			}

			# Expected response code 354 but got code "250", with message "250 2.1.0 Sender OK"
			else if(strpos($e->getMessage(), "250") !== false){
				// Keep re-trying, but don't send a notice to the admins
			}

			# Expected response code 250 but got code "432", with message "432 4.3.2 Concurrent connections limit exceeded. Visit https://aka.ms/concurrent_sending for more information.
			else if(strpos($e->getMessage(), "432") !== false){
				// Keep re-trying, but don't send a notice to the admins
			}

			# Failed to authenticate on SMTP server with username "info@kycdd.co.za" using 2 possible authenticators. Authenticator LOGIN returned Connection to tcp://smtp.office365.com:587 Timed Out. Authenticator XOAUTH2 returned Connection to tcp://smtp.office365.com:587 Timed Out
			else if(strpos($e->getMessage(), "Failed to authenticate") !== false){
				// Keep re-trying, but don't send a notice to the admins
			}

			# Connection to "tcp://smtp.office365.com:587" timed out.
			else if(stripos($e->getMessage(), "Timed Out") !== false){
				// Keep re-trying, but don't send a notice to the admins
			}

			 # Connection could not be established with host smtp.office365.com :stream_socket_client(): php_network_getaddresses: getaddrinfo failed: Temporary failure in name resolution
			else if(stripos($e->getMessage(), "Temporary failure in name resolution")){
				// Keep re-trying, but don't send a notice to the admins
			}

			# For all other errors, notify the admins
			else {
				# Collect recipients
				if($to_recipients  = $this->getTo()){
					$to_recipients = implode(", ", $to_recipients);
					$recipients[] = "to {$to_recipients}";
				}
				if($cc_recipients  = $this->getCc()){
					$cc_recipients = implode(", ", $cc_recipients);
					$recipients[] = "CC {$cc_recipients}";
				}
				if($bcc_recipients = $this->getBcc()){
					$bcc_recipients = implode(", ", $bcc_recipients);
					$recipients[] = "BCC {$bcc_recipients}";
				}
				$recipients = str::oxfordImplode($recipients);

				# Notify the admins of any unknown errors
				\App\Email\Email::notifyAdmins([
					"subject" => "{$e->getCode()} email error",
					"body" => "Got the following {$e->getCode()} error,
					after trying " . str::pluralise_if($tries, "time", true) . " to send the email {$recipients}:
					<br>
					<code>{$e->getMessage()}</code>",
					"backtrace" => str::backtrace(true, false),
				]);

				# Don't try again
				$tries = self::MAX_TRIES;
			}

			if($tries == self::MAX_TRIES){
				// Don't try more than 5 times
				Log::getInstance()->error([
					"title" => "Unable to send email",
					"message" => "The system was unable to send your email after {$tries} tries. The following error message has been logged with our engineers: {$e->getMessage()}. Please await their response.",
				]);

				# Set the error message so that it can be picked up by the method calling for the email to be sent
				$this->setErrorMessage($e->getMessage());

				return false;
			}

			# Try again
			sleep($tries);
			$tries++;

			return $this->sender($tries);
		}

		if($tries > 1){
			// If the email was sent successfully on a second/third try, notify admins

			# But take a break first
			sleep($tries);

			\App\Email\Email::notifyAdmins([
				"subject" => "Email sent successfully on try {$tries}",
				"body" => "An email to ".str::oxfordImplode($this->getTo())." with the subject line {$this->envelope->getSubject()} was successfully sent after {$tries} tries.",
			]);
		}

		return true;
	}

	/**
	 * Set the error message that was returned by the email server,
	 * if the email was not sent successfully.
	 *
	 * @param string|null $message
	 *
	 * @return void
	 */
	protected function setErrorMessage(?string $message): void
	{
		$this->error_message = $message;
	}

	/**
	 * Get the error message that was returned by the email server,
	 * if the email was not sent successfully.
	 *
	 * @return string|null
	 */
	public function getErrorMessage(): ?string
	{
		return $this->error_message;
	}

	/**
	 * Runs an SMTP TLS diagnostic against the configured SMTP server.
	 *
	 * This validates that the target SMTP server can be reached and that its TLS
	 * certificate chain is usable for the configured transport mode. For explicit
	 * TLS (`tls`) the diagnostic verifies `STARTTLS`. For implicit TLS (`ssl`) it
	 * verifies the certificate during the initial socket connection.
	 *
	 * @param int|null $timeout The socket timeout in seconds.
	 *
	 * @return array
	 */
	public function smtpTlsDiagnostic(?int $timeout = 10): array
	{
		$this->getEffectiveSmtpTransportSettings();

		$host = $this->smtp_transport_settings['email_smtp_host'];
		$port = (int)$this->smtp_transport_settings['email_smtp_port'];
		$encryption = strtolower($this->smtp_transport_settings['email_smtp_encryption'] ?: 'tls');
		$disable_certificate_verification = (bool)$this->smtp_transport_settings['disable_certificate_verification'];

		if(!$host || !$port){
			return [
				'ok' => false,
				'stage' => 'settings',
				'message' => 'The SMTP host or port is missing from the email configuration.',
			];
		}

		switch($encryption) {
		case 'tls':
			return $this->smtpStartTlsDiagnostic($host, $port, $timeout, $disable_certificate_verification);

		case 'ssl':
			return $this->smtpImplicitTlsDiagnostic($host, $port, $timeout, $disable_certificate_verification);

		default:
			return [
				'ok' => false,
				'stage' => 'settings',
				'message' => "The SMTP encryption method <code>{$this->smtp_transport_settings['email_smtp_encryption']}</code> is not supported for TLS diagnostics.",
			];
		}
	}

	/**
	 * Returns a human-readable explanation for TLS warnings captured from PHP/OpenSSL.
	 *
	 * @param array $warnings
	 *
	 * @return string
	 */
	public static function explainTlsWarnings(array $warnings): string
	{
		$text = implode("\n", $warnings);

		if(!$text){
			return 'TLS certificate validation failed during handshake.';
		}

		if(
			stripos($text, 'unable to get local issuer certificate') !== false ||
			stripos($text, 'unable to verify the first certificate') !== false
		){
			return 'TLS certificate validation failed: the SMTP server is probably not sending a complete certificate chain or intermediate certificate.';
		}

		if(stripos($text, 'self-signed certificate') !== false || stripos($text, 'self signed certificate') !== false){
			return 'TLS certificate validation failed: the SMTP server is using a self-signed certificate.';
		}

		if(stripos($text, 'certificate has expired') !== false || stripos($text, 'certificate expired') !== false){
			return 'TLS certificate validation failed: the SMTP server certificate has expired.';
		}

		if(
			stripos($text, 'Peer certificate CN=') !== false ||
			stripos($text, 'does not match expected CN') !== false ||
			stripos($text, 'peer certificate does not match') !== false ||
			stripos($text, 'hostname mismatch') !== false
		){
			return 'TLS certificate validation failed: the certificate name does not match the SMTP hostname.';
		}

		if(
			stripos($text, 'certificate verify failed') !== false ||
			stripos($text, 'ssl routines::certificate verify failed') !== false
		){
			return 'TLS certificate validation failed: OpenSSL could not verify the SMTP server certificate. Check that the certificate chain is complete, the certificate is still valid, and the SMTP hostname matches the certificate.';
		}

		return 'TLS certificate validation failed during handshake.';
	}

	/**
	 * Ensures the SMTP transport settings are available and returns them.
	 *
	 * @return array
	 */
	protected function getEffectiveSmtpTransportSettings(): array
	{
		if(!$this->smtp_transport_settings){
			# Platform emails are sent from the system mailbox (OAuth), never via platform SMTP,
			# so only the DKIM settings (used when signing for the local mail server) apply here
			$this->setSmtpTransportSettings([
				"email_smtp_host" => NULL,
				"email_smtp_port" => NULL,
				"email_smtp_encryption" => "TLS",
				"email_username" => $_ENV['email_username'],
				"email_password" => NULL,
				"disable_certificate_verification" => false,
				"dkim_private_key_file" => $_ENV['dkim_private_key'],
				"dkim_domain" => str::getRegisteredDomain(),
			]);
		}

		return $this->smtp_transport_settings;
	}

	/**
	 * Tests explicit TLS (`STARTTLS`) SMTP connectivity and certificate validation.
	 *
	 * @param string   $host
	 * @param int      $port
	 * @param int|null $timeout
	 *
	 * @return array
	 */
	private function smtpStartTlsDiagnostic(string $host, int $port, ?int $timeout = 10, ?bool $disable_certificate_verification = false): array
	{
		$errno = 0;
		$errstr = '';
		$warnings = [];

		$context = stream_context_create([
			'ssl' => $this->getDiagnosticSslContextOptions($host, $disable_certificate_verification),
		]);

		set_error_handler(function($severity, $message) use (&$warnings){
			$warnings[] = $message;
			return true;
		});

		try {
			$fp = stream_socket_client(
				"tcp://{$host}:{$port}",
				$errno,
				$errstr,
				$timeout,
				STREAM_CLIENT_CONNECT,
				$context
			);
		}
		finally {
			restore_error_handler();
		}

		if(!$fp){
			return [
				'ok' => false,
				'stage' => 'connect',
				'message' => $errstr ?: 'Could not connect to the SMTP server.',
				'warnings' => $warnings,
			];
		}

		stream_set_timeout($fp, $timeout);

		$greeting = fgets($fp, 515);
		if($greeting === false){
			fclose($fp);
			return [
				'ok' => false,
				'stage' => 'greeting',
				'message' => 'The SMTP server did not send a greeting banner.',
			];
		}

		fwrite($fp, "EHLO kycdd.local\r\n");
		$ehlo = $this->readSmtpResponse($fp);

		if(!$ehlo){
			fclose($fp);
			return [
				'ok' => false,
				'stage' => 'ehlo',
				'message' => 'The SMTP server did not respond to EHLO.',
			];
		}

		if(stripos($ehlo, 'STARTTLS') === false){
			fclose($fp);
			return [
				'ok' => false,
				'stage' => 'ehlo',
				'message' => 'The SMTP server does not advertise STARTTLS.',
				'raw' => trim($ehlo),
			];
		}

		fwrite($fp, "STARTTLS\r\n");
		$starttls = fgets($fp, 515);

		if($starttls === false || strpos($starttls, '220') !== 0){
			fclose($fp);
			return [
				'ok' => false,
				'stage' => 'starttls',
				'message' => 'The SMTP server refused STARTTLS.',
				'raw' => trim((string)$starttls),
			];
		}

		$warnings = [];
		set_error_handler(function($severity, $message) use (&$warnings){
			$warnings[] = $message;
			return true;
		});

		try {
			$crypto_ok = stream_socket_enable_crypto(
				$fp,
				true,
				STREAM_CRYPTO_METHOD_TLS_CLIENT
			);
		}
		finally {
			restore_error_handler();
		}

		$params = stream_context_get_params($fp);
		fclose($fp);

		if($crypto_ok !== true){
			return [
				'ok' => false,
				'stage' => 'tls_handshake',
				'message' => self::explainTlsWarnings($warnings),
				'warnings' => $warnings,
			];
		}

		$cert_chain = $params['options']['ssl']['peer_certificate_chain'] ?? [];

		return [
			'ok' => true,
			'stage' => 'tls_handshake',
			'message' => $disable_certificate_verification
				? 'TLS handshake succeeded with certificate verification disabled.'
				: 'TLS handshake and certificate verification succeeded.',
			'certificate_count' => count($cert_chain),
			'certificate_verification_disabled' => $disable_certificate_verification,
		];
	}

	/**
	 * Tests implicit TLS (`ssl`) SMTP connectivity and certificate validation.
	 *
	 * @param string   $host
	 * @param int      $port
	 * @param int|null $timeout
	 *
	 * @return array
	 */
	private function smtpImplicitTlsDiagnostic(string $host, int $port, ?int $timeout = 10, ?bool $disable_certificate_verification = false): array
	{
		$errno = 0;
		$errstr = '';
		$warnings = [];

		$context = stream_context_create([
			'ssl' => $this->getDiagnosticSslContextOptions($host, $disable_certificate_verification),
		]);

		set_error_handler(function($severity, $message) use (&$warnings){
			$warnings[] = $message;
			return true;
		});

		try {
			$fp = stream_socket_client(
				"ssl://{$host}:{$port}",
				$errno,
				$errstr,
				$timeout,
				STREAM_CLIENT_CONNECT,
				$context
			);
		}
		finally {
			restore_error_handler();
		}

		if(!$fp){
			return [
				'ok' => false,
				'stage' => 'connect_tls',
				'message' => $warnings ? self::explainTlsWarnings($warnings) : ($errstr ?: 'Could not connect to the SMTP server over implicit TLS.'),
				'warnings' => $warnings,
				'certificate_verification_disabled' => $disable_certificate_verification,
			];
		}

		stream_set_timeout($fp, $timeout);

		$greeting = fgets($fp, 515);
		$params = stream_context_get_params($fp);
		fclose($fp);

		if($greeting === false){
			return [
				'ok' => false,
				'stage' => 'greeting',
				'message' => 'The SMTP server accepted the TLS connection but did not send a greeting banner.',
			];
		}

		$cert_chain = $params['options']['ssl']['peer_certificate_chain'] ?? [];

		return [
			'ok' => true,
			'stage' => 'tls_handshake',
			'message' => $disable_certificate_verification
				? 'TLS handshake succeeded with certificate verification disabled.'
				: 'TLS handshake and certificate verification succeeded.',
			'certificate_count' => count($cert_chain),
			'certificate_verification_disabled' => $disable_certificate_verification,
		];
	}

	/**
	 * Returns the SSL context options to use for SMTP TLS diagnostics.
	 *
	 * The diagnostic should mirror the configured SMTP transport behaviour so that
	 * the preflight check matches the real send path.
	 *
	 * @param string $host
	 * @param bool   $disable_certificate_verification
	 *
	 * @return array
	 */
	private function getDiagnosticSslContextOptions(string $host, bool $disable_certificate_verification): array
	{
		$options = [
			'peer_name' => $host,
			'capture_peer_cert' => true,
			'capture_peer_cert_chain' => true,
			'SNI_enabled' => true,
		];

		if($disable_certificate_verification){
			$options['verify_peer'] = false;
			$options['verify_peer_name'] = false;
			$options['allow_self_signed'] = true;
			return $options;
		}

		$options['verify_peer'] = true;
		$options['verify_peer_name'] = true;
		$options['allow_self_signed'] = false;

		return $options;
	}

	/**
	 * Reads a potentially multi-line SMTP response.
	 *
	 * @param resource $fp
	 *
	 * @return string
	 */
	private function readSmtpResponse($fp): string
	{
		$response = '';

		while(($line = fgets($fp, 515)) !== false){
			$response .= $line;
			if(isset($line[3]) && $line[3] === ' '){
				break;
			}
		}

		return $response;
	}

	/**
	 * Set the custom SMTP transport settings.
	 * If this method is not called, the settings will be
	 * taken from the .env file.
	 *
	 * The settings array must* or should contain the following keys:
	 * - email_smtp_host*
	 * - email_smtp_port*
	 * - email_username*
	 * - email_password*
	 * - email_smtp_encryption
	 * - dkim_private_key_file
	 * - dkim_private_key
	 * - dkim_domain
	 *
	 * @param array $settings
	 *
	 * @return void
	 */
	public function setSmtpTransportSettings(array $settings): void
	{
		$this->smtp_transport_settings = $settings;

		# If the encryption setting is not set, default to TLS
		if(!$this->smtp_transport_settings['email_smtp_encryption']){
			$this->smtp_transport_settings['email_smtp_encryption'] = "TLS";
		}

		# If a DKIM private key file is set, and it exists, load it
		if($this->smtp_transport_settings['dkim_private_key_file'] && file_exists($this->smtp_transport_settings['dkim_private_key_file'])){
			$this->smtp_transport_settings['dkim_private_key'] = file_get_contents($this->smtp_transport_settings['dkim_private_key_file']);
		}
	}

	protected function getSmtpMailer(): Mailer
	{
		$this->getEffectiveSmtpTransportSettings();

		# Create the Transport ("ssl" is implicit TLS, "tls" upgrades the connection with STARTTLS)
		$encryption = strtolower($this->smtp_transport_settings['email_smtp_encryption'] ?: "TLS");
		$transport = new EsmtpTransport(
			$this->smtp_transport_settings['email_smtp_host'],
			(int)$this->smtp_transport_settings['email_smtp_port'],
			$encryption == "ssl"
		);
		$transport->setUsername((string)$this->smtp_transport_settings['email_username']);
		$transport->setPassword((string)$this->smtp_transport_settings['email_password']);

		if($this->smtp_transport_settings['disable_certificate_verification']){
			// This is a hack to allow self-signed certificates, which seems to be necessary for some email servers.
			/** @var SocketStream $stream */
			$stream = $transport->getStream();
			$stream->setStreamOptions(array(
				'ssl' => array(
					'verify_peer' => false,
					'verify_peer_name' => false,
					'allow_self_signed' => true,
				),
			));
		}

		// Create the Mailer using your created Transport
		return new Mailer($transport);
	}

	/**
	 * Returns the DKIM signer, if a DKIM key has been set.
	 *
	 * @return DkimSigner|null
	 */
	protected function getDkimSigner(): ?DkimSigner
	{
		$settings = $this->getEffectiveSmtpTransportSettings();

		if(!$settings['dkim_private_key'] || !$settings['dkim_domain']){
			return NULL;
		}

		return new DkimSigner($settings['dkim_private_key'], $settings['dkim_domain'], 'default');
	}

	/**
	 * Sends the message with the given mailer,
	 * DKIM signing it first if a DKIM key has been set.
	 *
	 * @param Mailer $mailer
	 *
	 * @return void
	 * @throws \Symfony\Component\Mailer\Exception\TransportExceptionInterface
	 */
	protected function sendWith(Mailer $mailer): void
	{
		$message = $this->envelope;

		if($signer = $this->getDkimSigner()){
			$message = $signer->sign($this->envelope);
		}

		# The envelope is taken from the unsigned message, as signing drops the Bcc header (and with it, the Bcc recipients)
		$mailer->send($message, Envelope::create($this->envelope));
	}

    public function notifyAdminsWorker(array $a): bool
	{
		extract($a);

		$email = new Email();

		# Message and body are confused sometimes
		$vars['variables']['body'] = $vars['variables']['body'] ?: $vars['variables']['message'];

		# Notify the generic email address
		// TODO Replace with all admin emails at some point
		$email->template("message", $vars['variables'])
			->to($_ENV['email_username'])
			->send();

		return true;
	}
}
