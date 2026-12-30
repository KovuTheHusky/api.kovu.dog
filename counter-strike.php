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

function createDefaultState(): stdClass
{
    $state = new stdClass();
    $state->Info = new stdClass();
    $state->Players = [];
    return $state;
}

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
                    if (!empty($wsDetails->title)) {
                        $json->Info["Map"] = $wsDetails->title;
                    }
                    $json->Info["MapImage"] = $wsDetails->preview_url ?? "";
                }
            } else {
                $clean_map = preg_replace("/^(?:de|cs|ar)_/", "", $map);

                if ($clean_map === "dust2") {
                    $clean_map = "Dust 2";
                } else {
                    $clean_map = ucwords(str_replace("_", " ", $clean_map));
                }

                $json->Info["Map"] = $clean_map;
                $json->Info["MapImage"] =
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
