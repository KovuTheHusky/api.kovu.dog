<?php

if (php_sapi_name() != "cli") {
    exit();
}

date_default_timezone_set("UTC");
error_reporting(E_ALL);
ini_set("log_errors", 1);
ini_set("error_log", __DIR__ . "/twitch.log");

require __DIR__ . "/configuration.php";

$tokenFile = __DIR__ . "/twitch.token.json";
$outputFile = __DIR__ . "/twitch.json";

function fetchTwitchToken(string $tokenFile): ?string
{
    $ch = curl_init("https://id.twitch.tv/oauth2/token");
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Content-Type: application/x-www-form-urlencoded",
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt(
        $ch,
        CURLOPT_POSTFIELDS,
        http_build_query([
            "client_id" => TWITCH_ID,
            "client_secret" => TWITCH_SECRET,
            "grant_type" => "client_credentials",
        ]),
    );
    curl_setopt($ch, CURLOPT_USERAGENT, "PHP");
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($response && $httpCode === 200) {
        $decoded = json_decode($response);
        if (isset($decoded->access_token)) {
            $expiresIn = isset($decoded->expires_in)
                ? (int) $decoded->expires_in
                : 3600;
            file_put_contents(
                $tokenFile,
                json_encode([
                    "access_token" => $decoded->access_token,
                    "expires_at" => time() + max(0, $expiresIn - 300),
                ]),
                LOCK_EX,
            );
            return $decoded->access_token;
        }
    }

    error_log("Failed to fetch Twitch OAuth token (HTTP $httpCode)");
    return null;
}

function getTwitchToken(string $tokenFile): ?string
{
    if (file_exists($tokenFile)) {
        $cached = json_decode((string) file_get_contents($tokenFile));
        if (
            isset($cached->access_token, $cached->expires_at) &&
            $cached->expires_at > time()
        ) {
            return $cached->access_token;
        }
    }

    return fetchTwitchToken($tokenFile);
}

function fetchTwitchStream(string $token): array
{
    $ch = curl_init(
        "https://api.twitch.tv/helix/streams?first=1&user_id=8597260",
    );
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer " . $token,
        "Client-Id: " . TWITCH_ID,
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "GET");
    curl_setopt($ch, CURLOPT_USERAGENT, "PHP");
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    return [$httpCode, $response];
}

$token = getTwitchToken($tokenFile);
if ($token === null) {
    file_put_contents($outputFile, "", LOCK_EX);
    exit(1);
}

[$httpCode, $response] = fetchTwitchStream($token);

if ($httpCode === 401) {
    $token = fetchTwitchToken($tokenFile);
    if ($token !== null) {
        [$httpCode, $response] = fetchTwitchStream($token);
    }
}

if ($response && $httpCode === 200) {
    $decoded = json_decode($response);
    if (
        isset($decoded->data) &&
        is_array($decoded->data) &&
        count($decoded->data) > 0
    ) {
        file_put_contents($outputFile, json_encode($decoded->data[0]), LOCK_EX);
    } else {
        file_put_contents($outputFile, "", LOCK_EX);
    }
} else {
    error_log("Failed to fetch Twitch stream status (HTTP $httpCode)");
    file_put_contents($outputFile, "", LOCK_EX);
}
