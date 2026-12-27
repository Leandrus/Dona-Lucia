<?php
declare(strict_types=1);

/**
 * Web Push nativo (RFC 8291 aes128gcm + RFC 8292 VAPID ES256) en PHP 8+ puro, sin Composer.
 */

function b64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function b64url_decode(string $data): ?string
{
    $data = trim($data);
    if ($data === '' || !preg_match('/^[A-Za-z0-9\-_]+={0,2}$/', $data)) {
        return null;
    }
    $data = strtr($data, '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode($data, true);
    return $decoded === false ? null : $decoded;
}

/**
 * Codifica una longitud ASN.1 DER.
 */
function asn1_len(int $length): string
{
    if ($length < 128) {
        return chr($length);
    }
    $bytes = '';
    $n = $length;
    while ($n > 0) {
        $bytes = chr($n & 0xFF) . $bytes;
        $n >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

/**
 * Envuelve una clave pública raw P-256 (65 bytes, 0x04||X||Y) en PEM SubjectPublicKeyInfo.
 */
function p256_public_raw_to_pem(string $raw65): ?string
{
    if (strlen($raw65) !== 65 || $raw65[0] !== "\x04") {
        return null;
    }
    // SEQUENCE { SEQUENCE { OID ecPublicKey, OID prime256v1 }, BIT STRING raw65 }
    $derHeader = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00";
    $der = $derHeader . $raw65;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/**
 * Envuelve una clave privada raw P-256 (32B) y pública raw (65B) en PEM EC PRIVATE KEY (SEC1).
 */
function p256_private_raw_to_pem(string $priv32, string $pub65): ?string
{
    if (strlen($priv32) !== 32 || strlen($pub65) !== 65 || $pub65[0] !== "\x04") {
        return null;
    }
    // ECPrivateKey ::= SEQUENCE { version(1), privateKey(OCTET STRING 32), [0] OID prime256v1, [1] BIT STRING pub65 }
    $body = "\x02\x01\x01"
        . "\x04\x20" . $priv32
        . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"
        . "\xa1\x44\x03\x42\x00" . $pub65;
    $der = "\x30" . asn1_len(strlen($body)) . $body;
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}

/**
 * Convierte firma ECDSA ASN.1 DER a formato raw IEEE P1363 (64 bytes: r || s).
 */
function ecdsa_der_to_raw64(string $der): ?string
{
    $pos = 0;
    $len = strlen($der);
    if ($len < 8 || ord($der[$pos++]) !== 0x30) {
        return null;
    }
    $seqLen = ord($der[$pos++]);
    if ($seqLen & 0x80) {
        $numBytes = $seqLen & 0x7F;
        $seqLen = 0;
        for ($i = 0; $i < $numBytes && $pos < $len; $i++) {
            $seqLen = ($seqLen << 8) | ord($der[$pos++]);
        }
    }
    if ($pos >= $len || ord($der[$pos++]) !== 0x02) {
        return null;
    }
    $rLen = ord($der[$pos++]);
    $r = substr($der, $pos, $rLen);
    $pos += $rLen;

    if ($pos >= $len || ord($der[$pos++]) !== 0x02) {
        return null;
    }
    $sLen = ord($der[$pos++]);
    $s = substr($der, $pos, $sLen);

    $r = ltrim($r, "\x00");
    $s = ltrim($s, "\x00");
    if (strlen($r) > 32 || strlen($s) > 32) {
        return null;
    }
    return str_pad($r, 32, "\x00", STR_PAD_LEFT) . str_pad($s, 32, "\x00", STR_PAD_LEFT);
}

/**
 * Extrae las coordenadas raw P-256 (pub 65B, priv 32B) de un recurso OpenSSLAssetKey.
 */
function p256_extract_raw_keys(OpenSSLAsymmetricKey $key): ?array
{
    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y'])) {
        return null;
    }
    $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
    $d = isset($details['ec']['d']) ? str_pad($details['ec']['d'], 32, "\x00", STR_PAD_LEFT) : '';
    if (strlen($x) !== 32 || strlen($y) !== 32) {
        return null;
    }
    return [
        'pub' => "\x04" . $x . $y,
        'priv' => $d,
    ];
}

/**
 * Crea un par de claves EC P-256 (funciona incluso en Windows sin openssl.cnf en PATH).
 */
function p256_generate_keypair(): ?OpenSSLAsymmetricKey
{
    $opts = [
        'curve_name' => 'prime256v1',
        'private_key_type' => OPENSSL_KEYTYPE_EC,
    ];
    $key = @openssl_pkey_new($opts);
    if ($key instanceof OpenSSLAsymmetricKey) {
        return $key;
    }

    // Fallback para instalaciones Windows de PHP que no definen OPENSSL_CONF
    $candidates = [
        dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf',
        'C:\\xampp\\apache\\conf\\openssl.cnf',
        'C:\\laragon\\bin\\apache\\openssl.cnf',
    ];
    foreach ($candidates as $cnf) {
        if (is_file($cnf)) {
            $opts['config'] = $cnf;
            $key = @openssl_pkey_new($opts);
            if ($key instanceof OpenSSLAsymmetricKey) {
                return $key;
            }
        }
    }
    return null;
}

/**
 * Genera un par de claves VAPID listo para .env.
 */
function webpush_generate_vapid_keys(): ?array
{
    $key = p256_generate_keypair();
    if (!$key instanceof OpenSSLAsymmetricKey) {
        return null;
    }
    $raw = p256_extract_raw_keys($key);
    if ($raw === null || strlen($raw['priv']) !== 32) {
        return null;
    }
    return [
        'public_key' => b64url_encode($raw['pub']),
        'private_key' => b64url_encode($raw['priv']),
    ];
}

/**
 * HKDF-SHA256 (RFC 5869) para longitud <= 32 bytes.
 */
function hkdf_sha256_expand_simple(string $salt, string $ikm, string $info, int $length): string
{
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $okm = hash_hmac('sha256', $info . "\x01", $prk, true);
    return substr($okm, 0, $length);
}

/**
 * Cifra un payload Web Push según RFC 8291 (content-encoding: aes128gcm).
 */
function webpush_encrypt_payload(string $plaintext, string $uaPublicB64, string $authB64): ?string
{
    if (!function_exists('openssl_pkey_derive')) {
        return null;
    }
    $uaPublicRaw = b64url_decode($uaPublicB64);
    $authSecret = b64url_decode($authB64);
    if ($uaPublicRaw === null || strlen($uaPublicRaw) !== 65 || $uaPublicRaw[0] !== "\x04") {
        return null;
    }
    if ($authSecret === null || strlen($authSecret) !== 16) {
        return null;
    }

    $uaPem = p256_public_raw_to_pem($uaPublicRaw);
    if ($uaPem === null) {
        return null;
    }
    $uaKey = openssl_pkey_get_public($uaPem);
    if (!$uaKey instanceof OpenSSLAsymmetricKey) {
        return null;
    }

    // Par efímero del servidor de aplicación (as_private, as_public)
    $asKey = p256_generate_keypair();
    if (!$asKey instanceof OpenSSLAsymmetricKey) {
        return null;
    }
    $asRaw = p256_extract_raw_keys($asKey);
    if ($asRaw === null) {
        return null;
    }
    $asPublicRaw = $asRaw['pub'];

    $sharedSecret = openssl_pkey_derive($uaKey, $asKey);
    if (!is_string($sharedSecret) || $sharedSecret === '') {
        return null;
    }
    $sharedSecret = str_pad($sharedSecret, 32, "\x00", STR_PAD_LEFT);

    // RFC 8291 sección 3.4: IKM = HKDF(salt=auth_secret, ikm=ecdh_secret, info="WebPush: info\0" || ua_public || as_public, L=32)
    $keyInfo = "WebPush: info\x00" . $uaPublicRaw . $asPublicRaw;
    $ikm = hkdf_sha256_expand_simple($authSecret, $sharedSecret, $keyInfo, 32);

    // RFC 8188: CEK (16 bytes) y NONCE (12 bytes)
    $salt = random_bytes(16);
    $cek = hkdf_sha256_expand_simple($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = hkdf_sha256_expand_simple($salt, $ikm, "Content-Encoding: nonce\x00", 12);

    // Delimitador final de registro RFC 8188: 0x02
    $padded = $plaintext . "\x02";
    $tag = '';
    $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        return null;
    }

    // Header RFC 8188: salt(16) || rs(4 BE, 4096) || idlen(1, 65) || keyid(65) || ciphertext || tag(16)
    return $salt . pack('N', 4096) . chr(65) . $asPublicRaw . $ciphertext . $tag;
}

/**
 * Construye el encabezado Authorization VAPID (RFC 8292) para un endpoint dado.
 */
function webpush_create_vapid_header(string $endpoint, string $subject, string $publicKeyB64, string $privateKeyB64): ?string
{
    $parts = parse_url($endpoint);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    $aud = strtolower((string) $parts['scheme']) . '://' . strtolower((string) $parts['host']);
    if (!empty($parts['port'])) {
        $aud .= ':' . (int) $parts['port'];
    }

    $pubRaw = b64url_decode($publicKeyB64);
    $privRaw = b64url_decode($privateKeyB64);
    if ($pubRaw === null || strlen($pubRaw) !== 65 || $privRaw === null || strlen($privRaw) !== 32) {
        return null;
    }

    $privPem = p256_private_raw_to_pem($privRaw, $pubRaw);
    if ($privPem === null) {
        return null;
    }
    $privKey = openssl_pkey_get_private($privPem);
    if (!$privKey instanceof OpenSSLAsymmetricKey) {
        return null;
    }

    $subject = trim($subject);
    if ($subject === '') {
        $subject = 'mailto:admin@localhost';
    }

    $headerB64 = b64url_encode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_UNESCAPED_SLASHES));
    $claimsB64 = b64url_encode((string) json_encode([
        'aud' => $aud,
        'exp' => time() + 12 * 3600,
        'sub' => $subject,
    ], JSON_UNESCAPED_SLASHES));

    $signingInput = $headerB64 . '.' . $claimsB64;
    $derSig = '';
    if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
        return null;
    }
    $rawSig = ecdsa_der_to_raw64($derSig);
    if ($rawSig === null) {
        return null;
    }

    $jwt = $signingInput . '.' . b64url_encode($rawSig);
    return sprintf('vapid t=%s, k=%s', $jwt, b64url_encode($pubRaw));
}

function webpush_is_configured(array $config): bool
{
    $wp = $config['webpush'] ?? [];
    if (empty($wp['enabled'])) {
        return false;
    }
    $pub = trim((string) ($wp['public_key'] ?? ''));
    $priv = trim((string) ($wp['private_key'] ?? ''));
    return $pub !== '' && $priv !== '' && function_exists('curl_multi_init') && function_exists('openssl_pkey_derive');
}

/**
 * Envía una notificación Web Push a todos los suscriptores públicos activos.
 */
function webpush_broadcast(PDO $pdo, array $config, array $payload, string $urgency = 'high'): array
{
    $result = ['sent' => 0, 'failed' => 0, 'pruned' => 0];
    if (!webpush_is_configured($config)) {
        return $result;
    }

    $wp = $config['webpush'];
    $subject = (string) ($wp['subject'] ?? 'mailto:admin@localhost');
    $pubKey = trim((string) $wp['public_key']);
    $privKey = trim((string) $wp['private_key']);
    $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($jsonPayload)) {
        return $result;
    }

    try {
        $rows = $pdo->query('SELECT `id`, `endpoint`, `p256dh`, `auth` FROM `push_subscriptions`')->fetchAll();
    } catch (Throwable) {
        // Si la tabla push_subscriptions aún no fue migrada, no interrumpir el flujo
        return $result;
    }

    if (empty($rows)) {
        return $result;
    }

    $chunks = array_chunk($rows, 25);
    $staleIds = [];

    foreach ($chunks as $chunk) {
        $mh = curl_multi_init();
        if ($mh === false) {
            $result['failed'] += count($chunk);
            continue;
        }
        $handles = [];

        foreach ($chunk as $row) {
            $endpoint = (string) $row['endpoint'];
            $body = webpush_encrypt_payload($jsonPayload, (string) $row['p256dh'], (string) $row['auth']);
            $authHeader = webpush_create_vapid_header($endpoint, $subject, $pubKey, $privKey);

            if ($body === null || $authHeader === null) {
                $result['failed']++;
                continue;
            }

            $ch = curl_init($endpoint);
            if ($ch === false) {
                $result['failed']++;
                continue;
            }

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/octet-stream',
                    'Content-Encoding: aes128gcm',
                    'Content-Length: ' . strlen($body),
                    'TTL: 3600',
                    'Urgency: ' . ($urgency === 'normal' ? 'normal' : 'high'),
                    'Authorization: ' . $authHeader,
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);

            curl_multi_add_handle($mh, $ch);
            $handles[] = ['ch' => $ch, 'id' => (int) $row['id']];
        }

        if (!empty($handles)) {
            $running = null;
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running > 0) {
                    curl_multi_select($mh, 0.5);
                }
            } while ($running > 0 && $status === CURLM_OK);

            foreach ($handles as $entry) {
                $ch = $entry['ch'];
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($httpCode >= 200 && $httpCode < 300) {
                    $result['sent']++;
                } elseif ($httpCode === 404 || $httpCode === 410) {
                    $staleIds[] = $entry['id'];
                    $result['pruned']++;
                } else {
                    $result['failed']++;
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
        }

        curl_multi_close($mh);
    }

    if (!empty($staleIds)) {
        try {
            $placeholders = implode(',', array_fill(0, count($staleIds), '?'));
            $del = $pdo->prepare("DELETE FROM `push_subscriptions` WHERE `id` IN ({$placeholders})");
            $del->execute($staleIds);
        } catch (Throwable) {
            // Ignorar errores de limpieza puntual
        }
    }

    return $result;
}
