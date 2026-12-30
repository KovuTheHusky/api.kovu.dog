<?php

if (php_sapi_name() != "cli") {
    exit();
}

declare(ticks=1);

function shutdown()
{
    file_put_contents(__DIR__ . "/counter-strike.json", "", LOCK_EX);
    exit();
}

register_shutdown_function("shutdown");
pcntl_signal(SIGINT, "shutdown");
pcntl_signal(SIGTERM, "shutdown");

date_default_timezone_set("UTC");
error_reporting(E_ALL);
ini_set("log_errors", 1);
ini_set("error_log", __DIR__ . "/counter-strike.log");

use xPaw\SourceQuery\SourceQuery;

require __DIR__ . "/configuration.php";
require __DIR__ . "/vendor/autoload.php";

$jsonFile = __DIR__ . "/counter-strike.json";

const CS2_MAPS_BASE_URL = "https://raw.githubusercontent.com/MurkyYT/cs2-map-icons/main/";
const CS2_MAPS_MANIFEST_URL = CS2_MAPS_BASE_URL . "data/available.json";
const CS2_MAPS_REFRESH_TTL = 86400;
const CS2_MAPS_RETRY_TTL = 3600;

function createDefaultState(): stdClass
{
    $state = new stdClass();
    $state->Info = new stdClass();
    $state->Players = [];
    return $state;
}

function fetchCs2MapsManifest(): ?array
{
    $ch = curl_init(CS2_MAPS_MANIFEST_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_USERAGENT, "PHP");
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($response !== false && $httpCode === 200) {
        $decoded = json_decode($response, true);
        if (isset($decoded["maps"]) && is_array($decoded["maps"])) {
            return $decoded["maps"];
        }
    }

    error_log("Failed to fetch CS2 maps manifest (HTTP $httpCode)");
    return null;
}

function resolveMapAssetUrl(string $path): string
{
    if (preg_match("#^https?://#i", $path)) {
        return $path;
    }

    return CS2_MAPS_BASE_URL . ltrim($path, "/");
}

function selectMapThumbnail(array $thumbPaths, string $map): ?string
{
    $firstValid = null;
    $lowestCleanNum = null;
    $lowestCleanPath = null;
    $lowestOtherNum = null;
    $lowestOtherPath = null;

    foreach ($thumbPaths as $path) {
        if (!is_string($path) || $path === "") {
            continue;
        }
        if ($firstValid === null) {
            $firstValid = $path;
        }

        $filename = basename((string) parse_url($path, PHP_URL_PATH));
        if ($map !== "" && stripos($filename, $map) === 0) {
            $suffix = substr($filename, strlen($map));
            if (preg_match("/^(?:_[a-z]+)?\.[^.]+$/i", $suffix)) {
                return resolveMapAssetUrl($path);
            }
            if (
                preg_match("/^_(\d+)(?:_[a-z]+)?\.[^.]+$/i", $suffix, $matches)
            ) {
                $num = (int) $matches[1];
                if ($lowestCleanNum === null || $num < $lowestCleanNum) {
                    $lowestCleanNum = $num;
                    $lowestCleanPath = $path;
                }
                continue;
            }
            if (preg_match("/^_(\d+)(?:_|\.)/", $suffix, $matches)) {
                $num = (int) $matches[1];
                if ($lowestOtherNum === null || $num < $lowestOtherNum) {
                    $lowestOtherNum = $num;
                    $lowestOtherPath = $path;
                }
            }
        } elseif (
            preg_match("/_(\d+)(?:_[a-z]+)?\.[^.]+$/i", $filename, $matches)
        ) {
            $num = (int) $matches[1];
            if ($lowestOtherNum === null || $num < $lowestOtherNum) {
                $lowestOtherNum = $num;
                $lowestOtherPath = $path;
            }
        }
    }

    if ($lowestCleanPath !== null) {
        return resolveMapAssetUrl($lowestCleanPath);
    }

    if ($lowestOtherPath !== null) {
        return resolveMapAssetUrl($lowestOtherPath);
    }

    return $firstValid !== null ? resolveMapAssetUrl($firstValid) : null;
}

$mapsManifest = [];
$mapsManifestFetchedAt = 0;

$json = null;
if (file_exists($jsonFile) && filesize($jsonFile) > 0) {
    $decoded = json_decode(file_get_contents($jsonFile));
    if (is_object($decoded)) {
        $json = $decoded;
    }
}
if (!$json) {
    $json = createDefaultState();
}

while (true) {
    $query = new SourceQuery();
    try {
        $query->Connect(COUNTERSTRIKE_IP, 27015);
        $query->SetRconPassword(COUNTERSTRIKE_PASSWORD);
        while (true) {
            time_sleep_until(time() + 5);
            $json->Info = $query->GetInfo();
            $map = $json->Info["Map"] ?? "";

            if (strpos($map, "workshop/") === 0) {
                preg_match('/^workshop\/([0-9]+)\/.+$/', $map, $matches);
                if (isset($matches[1])) {
                    $wsid = $matches[1];
                    $ch = curl_init();
                    curl_setopt(
                        $ch,
                        CURLOPT_URL,
                        "https://api.steampowered.com/ISteamRemoteStorage/GetPublishedFileDetails/v1/",
                    );
                    curl_setopt($ch, CURLOPT_POST, true);
                    curl_setopt(
                        $ch,
                        CURLOPT_POSTFIELDS,
                        http_build_query([
                            "key" => COUNTERSTRIKE_SECRET,
                            "itemcount" => 1,
                            "publishedfileids" => [$wsid],
                        ]),
                    );
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    $server_output = curl_exec($ch);
                    $ws =
                        $server_output !== false
                            ? json_decode($server_output)
                            : null;
                    $wsDetails = $ws->response->publishedfiledetails[0] ?? null;
                    $json->Info["MapName"] = !empty($wsDetails->title)
                        ? $wsDetails->title
                        : $map;
                    $json->Info["MapImage"] = $wsDetails->preview_url ?? "";
                }
            } else {
                $now = time();
                $needsRefresh =
                    $mapsManifestFetchedAt === 0 ||
                    $now - $mapsManifestFetchedAt >= CS2_MAPS_REFRESH_TTL ||
                    (!isset($mapsManifest[$map]) &&
                        $now - $mapsManifestFetchedAt >= CS2_MAPS_RETRY_TTL);
                if ($needsRefresh) {
                    $fetched = fetchCs2MapsManifest();
                    if ($fetched !== null) {
                        $mapsManifest = $fetched;
                    }
                    $mapsManifestFetchedAt = $now;
                }

                $mapInfo = $mapsManifest[$map] ?? null;

                $clean_map = preg_replace("/^(?:de|cs|ar)_/", "", $map);

                if ($clean_map === "dust2") {
                    $clean_map = "Dust 2";
                } else {
                    $clean_map = ucwords(str_replace("_", " ", $clean_map));
                }

                $json->Info["MapName"] =
                    is_array($mapInfo) && !empty($mapInfo["display_name"])
                        ? $mapInfo["display_name"]
                        : $clean_map;

                $thumbUrl =
                    is_array($mapInfo) &&
                    isset($mapInfo["thumb_paths"]) &&
                    is_array($mapInfo["thumb_paths"])
                        ? selectMapThumbnail($mapInfo["thumb_paths"], $map)
                        : null;

                $json->Info["MapImage"] =
                    $thumbUrl ??
                    "https://raw.githubusercontent.com/thecs2cup-sys/cs2-maps-images/main/" .
                        rawurlencode($clean_map) .
                        ".webp";
            }
            $status = $query->Rcon("status");

            preg_match_all(
                "/^\s*\d+\s+.*\s+'(.+)'/m",
                $status,
                $matches,
                PREG_SET_ORDER,
            );

            $arr = [];

            foreach ($matches as $match) {
                $arr[] = [
                    "name" => $match[1],
                ];
            }

            $json->Players = $arr;
            file_put_contents($jsonFile, json_encode($json), LOCK_EX);
        }
    } catch (Throwable $e) {
        $query->Disconnect();
        $json = createDefaultState();
        file_put_contents($jsonFile, "", LOCK_EX);
        error_log($e->getMessage());
        sleep(5);
    }
}
