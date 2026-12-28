<?php

/**
 * Server identity, claims and payload verification for the Qbix Server.
 *
 * These used to live on Q_Utils — a class name the PLATFORM also defines. In
 * --app mode the Platform's Q_Utils wins, and it has none of these methods, so
 * every call died with "Call to undefined method". The webserver must only use
 * members of a shared class that the Platform also declares; anything else
 * belongs on a webserver-only class, which is what this is.
 *
 * @class Q_WebServer_Identity
 */
class Q_WebServer_Identity
{

	/**
	 * Verify a signed data array
	 * @method verify
	 * @static
	 * @param {array} $data Data with signature
	 * @param {string} $secret
	 * @return {boolean}
	 */
	static function verify($data, $secret = null)
	{
		$sf = Q_Config::get('Q', 'internal', 'sigField', 'sig');
		$fieldKey = "Q.$sf";
		$receivedSig = $data[$fieldKey] ?? ($data['Q'][$sf] ?? null);
		if (!is_string($receivedSig) || $receivedSig === '') return false;

		// Remove sig, recompute
		unset($data[$fieldKey]);
		if (isset($data['Q'][$sf])) unset($data['Q'][$sf]);

		$expected = Q_Utils::signature($data, $secret);
		return hash_equals($expected, $receivedSig);
	}

	/**
	 * Get or generate this server's identity (cert + fingerprint).
	 * Stored in local/server.crt and local/server.key.
	 * @method serverIdentity
	 * @static
	 * @return {array} With 'fingerprint', 'cert', 'key' paths
	 */
	static function serverIdentity()
	{
		$base = defined('APP_DIR') ? APP_DIR : dirname(Q_WebServer::$rootDir);
		$localDir = $base . DS . 'local';
		$certFile = $localDir . DS . 'server.crt';
		$keyFile = $localDir . DS . 'server.key';
		$fpFile = $localDir . DS . 'server.fingerprint';

		// Reused only while it is a real pair. A failed signing used to leave
		// an empty certificate and fingerprint here, and finding the files,
		// every later start kept that empty identity for good; such a pair is
		// now made again. A good one is never replaced: its fingerprint is
		// this server's identity to the rest of the cluster.
		$existing = Q_WebServer_Certificate::fromFiles($certFile, $keyFile);
		$fp = is_file($fpFile) ? trim((string) @file_get_contents($fpFile)) : '';
		if ($existing and $existing->isUsable() and $fp !== '') {
			return array(
				'fingerprint' => $fp,
				'cert' => $certFile,
				'key' => $keyFile,
			);
		}

		// Generate, through the same provider chain as the HTTPS certificate,
		// so a system that refuses one method still gets an identity -- and
		// without Q_Utils, which in --app mode is the Platform's class.
		$me = function_exists('gethostname') ? (gethostname() ?: 'qbix-server') : 'qbix-server';
		$c = Q_WebServer_Certificate_Factory::create(array($me), 3650);
		if (!$c) return null;

		if (!is_dir($localDir)) @mkdir($localDir, 0700, true);
		if (!Q_WebServer_Certificate_Store::writeAtomic($keyFile, $c->keyPem, 0600)
			or !Q_WebServer_Certificate_Store::writeAtomic($certFile, $c->certPem, 0644)
			or !Q_WebServer_Certificate_Store::writeAtomic($fpFile, $c->fingerprint(), 0644)) {
			return null;
		}

		return array(
			'fingerprint' => $c->fingerprint(),
			'cert' => $certFile,
			'key' => $keyFile,
		);
	}

	/**
	 * Sign any claim template with this server's P-256 key.
	 * Adds key[] and sig[] fields. If they already exist, appends (multisig).
	 * @method signClaim
	 * @static
	 */
	static function signClaim($claim)
	{
		$keyPair = self::claimingKeyPair();
		if (!$keyPair) return $claim;

		if (empty($claim['ocp'])) $claim['ocp'] = 1;

		$signerKey = 'data:key/es256;base64,' . $keyPair['publicKeyBase64'];

		$keys = isset($claim['key']) ? (is_array($claim['key']) ? $claim['key'] : array($claim['key'])) : array();
		$sigs = isset($claim['sig']) ? (is_array($claim['sig']) ? $claim['sig'] : array($claim['sig'])) : array();

		if (!in_array($signerKey, $keys, true)) {
			$keys[] = $signerKey;
			$sigs[] = null;
		}

		// Sort keys lexicographically (OCP convention)
		$pairs = array();
		foreach ($keys as $i => $k) {
			$pairs[] = array('key' => $k, 'sig' => $sigs[$i] ?? null);
		}
		usort($pairs, function ($a, $b) { return strcmp($a['key'], $b['key']); });
		$keys = array_column($pairs, 'key');
		$sigs = array_column($pairs, 'sig');

		$claim['key'] = $keys;
		$claim['sig'] = $sigs;

		// Canonicalize — must strip sig[] before hashing (OCP convention)
		$forSigning = $claim;
		unset($forSigning['sig']);
		$canonical = self::jcsCanonicalize($forSigning);

		$privKey = openssl_pkey_get_private($keyPair['privateKeyPem']);
		$derSig = '';
		openssl_sign($canonical, $derSig, $privKey, OPENSSL_ALGO_SHA256);

		$idx = array_search($signerKey, $keys, true);
		$sigs[$idx] = base64_encode(self::derToRawP256($derSig));
		$claim['sig'] = $sigs;

		return $claim;
	}

	/**
	 * Generate a signed OpenClaim for this server's identity.
	 * Published at /.well-known/openclaiming/{hostname}/server.json
	 * @method serverClaim
	 * @static
	 * @param {string} $hostname
	 * @return {array|null} The signed claim as an array
	 */
	static function serverClaim($hostname)
	{
		$identity = self::serverIdentity();
		$keyPair = self::claimingKeyPair();
		if (!$identity || !$keyPair) return null;

		$claim = array(
			'ocp' => 1,
			'iss' => $hostname . '/server',
			'stm' => array(
				'type' => 'server',
				'software' => 'Qbix Server',
				'version' => Q_WebServer::version(),
				'fingerprint' => $identity['fingerprint'],
				'endpoints' => array(
					'event' => '/Q/event',
					'health' => '/Q/health',
					'openapi' => '/.well-known/openapi.json',
					'mcp' => '/.well-known/mcp.json',
				),
			),
			'iat' => time(),
			'key' => array('data:key/es256;base64,' . $keyPair['publicKeyBase64']),
		);

		// Canonicalize: RFC 8785 / JCS — sorted keys, no sig field
		$canonical = self::jcsCanonicalize($claim);

		// Sign with ES256 (P-256 + SHA-256)
		$privKey = openssl_pkey_get_private($keyPair['privateKeyPem']);
		$derSig = '';
		openssl_sign($canonical, $derSig, $privKey, OPENSSL_ALGO_SHA256);

		// Convert DER signature to raw r||s (64 bytes) for OCP wire format
		$rawSig = self::derToRawP256($derSig);

		$claim['sig'] = array(base64_encode($rawSig));

		return $claim;
	}

	// Kept here, not in Q_Utils: in --app mode that is the Platform's class, which has none of these.

	/**
	 * Get or generate a P-256 (ES256) key pair for OpenClaiming.
	 * Separate from the TLS cert — this is for signing claims.
	 * @method claimingKeyPair
	 * @static
	 * @return {array} With 'publicKeyPem', 'publicKeyBase64', 'privateKeyPem'
	 */
	static function claimingKeyPair()
	{
		$base = defined('APP_DIR') ? APP_DIR : dirname(Q_WebServer::$rootDir);
		$localDir = $base . DS . 'local';
		$pubFile = $localDir . DS . 'claim.pub';
		$privFile = $localDir . DS . 'claim.key';

		if (file_exists($pubFile) && file_exists($privFile)) {
			$pubPem = file_get_contents($pubFile);
			$privPem = file_get_contents($privFile);
			// Extract raw public key bytes for data URI
			$pubKey = openssl_pkey_get_public($pubPem);
			$details = openssl_pkey_get_details($pubKey);
			$derPub = $details['key'];
			// Strip PEM headers to get base64
			$b64 = str_replace(array("-----BEGIN PUBLIC KEY-----", "-----END PUBLIC KEY-----", "\n", "\r"), '', $derPub);
			return array(
				'publicKeyPem' => $pubPem,
				'publicKeyBase64' => $b64,
				'privateKeyPem' => $privPem,
			);
		}

		if (!function_exists('openssl_pkey_new')) return null;

		$key = openssl_pkey_new(array(
			'curve_name' => 'prime256v1',
			'private_key_type' => OPENSSL_KEYTYPE_EC,
		));
		if (!$key) return null;

		$details = openssl_pkey_get_details($key);
		openssl_pkey_export($key, $privPem);
		$pubPem = $details['key'];

		if (!is_dir($localDir)) @mkdir($localDir, 0700, true);
		file_put_contents($pubFile, $pubPem);
		file_put_contents($privFile, $privPem);
		chmod($privFile, 0600);

		$b64 = str_replace(array("-----BEGIN PUBLIC KEY-----", "-----END PUBLIC KEY-----", "\n", "\r"), '', $pubPem);

		return array(
			'publicKeyPem' => $pubPem,
			'publicKeyBase64' => $b64,
			'privateKeyPem' => $privPem,
		);
	}

	/**
	 * Convert DER-encoded ECDSA signature to raw r||s (64 bytes).
	 * OCP uses raw r||s, OpenSSL produces DER.
	 * @method derToRawP256
	 * @static
	 */
	static function derToRawP256($der)
	{
		// DER: 30 <len> 02 <rlen> <r> 02 <slen> <s>
		$offset = 2; // skip 30 <len>
		if (ord($der[1]) > 127) $offset++; // long form length

		// R
		$rLen = ord($der[$offset + 1]);
		$r = substr($der, $offset + 2, $rLen);
		$offset += 2 + $rLen;

		// S
		$sLen = ord($der[$offset + 1]);
		$s = substr($der, $offset + 2, $sLen);

		// Strip leading zero padding, then pad to 32 bytes
		$r = ltrim($r, "\x00");
		$s = ltrim($s, "\x00");
		$r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
		$s = str_pad($s, 32, "\x00", STR_PAD_LEFT);

		return $r . $s; // 64 bytes
	}

	/**
	 * Convert raw r||s (64 bytes) back to DER for OpenSSL verification.
	 * @method rawToDerP256
	 * @static
	 */
	static function rawToDerP256($raw)
	{
		$r = substr($raw, 0, 32);
		$s = substr($raw, 32, 32);

		// Add leading zero if high bit set (positive integer in ASN.1)
		if (ord($r[0]) >= 0x80) $r = "\x00" . $r;
		if (ord($s[0]) >= 0x80) $s = "\x00" . $s;

		$rEnc = "\x02" . chr(strlen($r)) . $r;
		$sEnc = "\x02" . chr(strlen($s)) . $s;
		$body = $rEnc . $sEnc;

		return "\x30" . chr(strlen($body)) . $body;
	}

	/**
	 * RFC 8785 / JCS canonicalization — sorted keys, deterministic JSON.
	 * Compatible with Q_Data::canonicalize() in the Platform.
	 * @method jcsCanonicalize
	 * @static
	 */
	static function jcsCanonicalize($data)
	{
		if (is_array($data)) {
			if (self::isAssoc($data)) {
				ksort($data, SORT_STRING);
				$parts = array();
				foreach ($data as $k => $v) {
					$parts[] = json_encode($k) . ':' . self::jcsCanonicalize($v);
				}
				return '{' . implode(',', $parts) . '}';
			} else {
				$parts = array();
				foreach ($data as $v) {
					$parts[] = self::jcsCanonicalize($v);
				}
				return '[' . implode(',', $parts) . ']';
			}
		}
		return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	private static function isAssoc($arr)
	{
		if (!is_array($arr) || $arr === array()) return false;
		return array_keys($arr) !== range(0, count($arr) - 1);
	}
}
