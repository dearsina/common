<?php

namespace App\Common\OAuth2;

/**
 * Encrypts the secret columns of the `oauth_token` table (`token` and
 * `refresh_token`) at rest.
 *
 * Scheme (same primitive as API\Meta\Whatsapp\TokenVault and API\Xero\AppConfig):
 * libsodium secretbox (XSalsa20-Poly1305, authenticated encryption) with a
 * fresh random 24-byte nonce per value. Stored format:
 *
 * <code>
 * enc:v1:base64(nonce . ciphertext_with_mac)
 * </code>
 *
 * The SQL layer calls this class automatically: values written to
 * `oauth_token.token`/`oauth_token.refresh_token` through the query builder
 * (insert/update) are encrypted, and the same columns are decrypted when they
 * are selected through the query builder (main table or join). Application
 * code therefore keeps working with plaintext tokens in memory.
 *
 * Legacy rows that still hold plaintext are passed through unchanged by
 * decrypt(), so they keep working until bin/oauth-token-encrypt-existing.php
 * has migrated them.
 */
final class OAuthTokenCipher {
	/**
	 * The environment variable holding the key.
	 *
	 * NOTE: despite the "SALT" in its name, this is a secret ENCRYPTION KEY, not a
	 * salt. It must be a base64-encoded 32-byte random value, must be kept secret,
	 * and must never be rotated without first re-encrypting every row. The name
	 * was chosen by the operators and is kept as requested.
	 *
	 * Generate a value with:
	 * <code>
	 * php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
	 * </code>
	 */
	public const KEY_ENV = "OAUTH_TOKEN_SALT";

	/**
	 * Prefix identifying a value encrypted by this class (version 1 of the scheme).
	 */
	public const PREFIX = "enc:v1:";

	/**
	 * Every encrypted value starts with this, whatever its version.
	 */
	private const ENCRYPTED_MARKER = "enc:";

	/**
	 * The table and the columns that hold secrets.
	 */
	public const TABLE = "oauth_token";
	public const COLUMNS = ["token", "refresh_token"];

	/**
	 * Is the given column of the given table one this class protects?
	 *
	 * @param string|null $table
	 * @param string|null $column
	 *
	 * @return bool
	 */
	public static function isSecretColumn(?string $table, ?string $column): bool
	{
		if(!$table || !$column){
			return false;
		}
		return strtolower($table) === self::TABLE && in_array(strtolower($column), self::COLUMNS, true);
	}

	/**
	 * Is the value already encrypted (with any version of the scheme)?
	 *
	 * @param mixed $value
	 *
	 * @return bool
	 */
	public static function isEncrypted($value): bool
	{
		return is_string($value) && str_starts_with($value, self::ENCRYPTED_MARKER);
	}

	/**
	 * Encrypts a token. NULL and empty strings are returned unchanged (there is
	 * nothing secret to protect), as are values that are already encrypted, so
	 * the method is idempotent.
	 *
	 * Throws if the key is missing or invalid: a token must never be written in
	 * plaintext because of a configuration error.
	 *
	 * @param mixed $value
	 *
	 * @return mixed
	 * @throws \RuntimeException
	 */
	public static function encrypt($value)
	{
		if($value === NULL || $value === ""){
			return $value;
		}

		if(!is_scalar($value)){
			throw new \InvalidArgumentException("OAuth tokens must be strings to be encrypted.");
		}

		$value = (string)$value;

		if(self::isEncrypted($value)){
			return $value;
		}

		$key = self::key();
		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		$ciphertext = sodium_crypto_secretbox($value, $nonce, $key);
		sodium_memzero($key);

		return self::PREFIX . base64_encode($nonce . $ciphertext);
	}

	/**
	 * Decrypts a token. Values without the `enc:` marker are legacy plaintext and
	 * are returned unchanged. Encrypted values that cannot be decrypted (missing
	 * key, wrong key, tampered or unknown version) throw, rather than handing
	 * ciphertext to an OAuth provider.
	 *
	 * @param mixed $value
	 *
	 * @return mixed
	 * @throws \RuntimeException
	 */
	public static function decrypt($value)
	{
		if(!self::isEncrypted($value)){
			return $value;
		}

		if(!str_starts_with($value, self::PREFIX)){
			throw new \RuntimeException("The stored OAuth token uses an unsupported encryption format.");
		}

		$payload = base64_decode(substr($value, strlen(self::PREFIX)), true);
		if($payload === false || strlen($payload) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES){
			throw new \RuntimeException("The stored OAuth token is malformed.");
		}

		$nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		$ciphertext = substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

		$key = self::key();
		$plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
		sodium_memzero($key);

		if($plaintext === false){
			throw new \RuntimeException("The stored OAuth token could not be decrypted. Check that " . self::KEY_ENV . " is the key the token was encrypted with.");
		}

		return $plaintext;
	}

	/**
	 * Length of the stored value once a plaintext of the given byte length is
	 * encrypted. Used to check that the columns are wide enough.
	 *
	 * @param int $plaintext_length
	 *
	 * @return int
	 */
	public static function encryptedLength(int $plaintext_length): int
	{
		$raw = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES + $plaintext_length;
		return strlen(self::PREFIX) + 4 * (int)ceil($raw / 3);
	}

	/**
	 * Returns TRUE if a usable key is configured.
	 *
	 * @return bool
	 */
	public static function isConfigured(): bool
	{
		try {
			$key = self::key();
			sodium_memzero($key);
			return true;
		}
		catch(\RuntimeException $e) {
			return false;
		}
	}

	/**
	 * Loads the key from the environment. Fails loudly if it is missing or malformed.
	 *
	 * @return string The raw 32-byte key
	 * @throws \RuntimeException
	 */
	private static function key(): string
	{
		$encoded = trim((string)(($_ENV[self::KEY_ENV] ?? getenv(self::KEY_ENV)) ?: ""));

		if($encoded === ""){
			throw new \RuntimeException(self::KEY_ENV . " is not set. OAuth tokens cannot be encrypted or decrypted without it.");
		}

		$key = base64_decode($encoded, true);
		if($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES){
			throw new \RuntimeException(self::KEY_ENV . " must be a base64-encoded " . SODIUM_CRYPTO_SECRETBOX_KEYBYTES . "-byte key.");
		}

		return $key;
	}
}
