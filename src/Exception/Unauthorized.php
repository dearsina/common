<?php


namespace App\Common\Exception;


/**
 * Class Unauthorized
 * @package App\Common\Exception
 */
class Unauthorized extends Prototype{
	/**
	 * Unauthorized constructor.
	 *
	 * @param string          $public_message  The message you want to sent back to the API requester
	 * @param string|null     $private_message The message you want to log for the admins.
	 * @param int             $code            The http response code to issue with this error, default 401
	 * @param \Exception|null $previous
	 * @param bool            $recorded Whether the application already recorded a typed access denial.
	 */
	public function __construct(string $public_message, ?string $private_message = NULL, $code = 401, ?\Exception $previous = NULL, bool $recorded = false)
	{
		if(!$recorded){
			if(class_exists(\App\AccessViolation\Recorder::class)){
				\App\AccessViolation\Recorder::denied();
			}
			else {
				self::logException("Unauthorized", $private_message ?: $public_message, $code);
			}
		}
		parent::__construct($public_message, $code, $previous);
	}
}
