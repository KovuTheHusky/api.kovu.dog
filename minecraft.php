<?php

if (php_sapi_name() != "cli") {
    exit();
}

declare(ticks=1);

$txtFile = __DIR__ . "/minecraft.txt";
$jsonFile = __DIR__ . "/minecraft.json";

function shutdown()
{
    global $txtFile, $jsonFile;
    if (file_exists($txtFile)) {
        unlink($txtFile);
    }
    file_put_contents($jsonFile, "", LOCK_EX);
    exit();
}

register_shutdown_function("shutdown");
pcntl_signal(SIGINT, "shutdown");
pcntl_signal(SIGTERM, "shutdown");

date_default_timezone_set("UTC");
error_reporting(E_ALL);
ini_set("log_errors", 1);
ini_set("error_log", __DIR__ . "/minecraft.log");

use xPaw\MinecraftQuery;
use xPaw\SourceQuery\SourceQuery;

require __DIR__ . "/configuration.php";
require __DIR__ . "/vendor/autoload.php";

function createDefaultState(): stdClass
{
    $state = new stdClass();
    $state->Info = new stdClass();
    $state->Players = [];
    $state->Tickrate = array_fill(0, 60, 20.0);
    $state->Ticktime = array_fill(0, 60, 0.0);
    return $state;
}

$json = null;
if (file_exists($jsonFile) && filesize($jsonFile) > 0) {
    $decoded = json_decode(file_get_contents($jsonFile));
    if (
        is_object($decoded) &&
        isset($decoded->Tickrate, $decoded->Ticktime) &&
        is_array($decoded->Tickrate) &&
        is_array($decoded->Ticktime)
    ) {
        $json = $decoded;
    }
}
if (!$json) {
    $json = createDefaultState();
}

while (true) {
    $query = new MinecraftQuery();
    $rcon = new SourceQuery();

    try {
        $rcon->Connect(MINECRAFT_IP, 25575, 1);
        $rcon->SetRconPassword(MINECRAFT_PASSWORD);

        while (true) {
            time_sleep_until(time() + 5);

            while (count($json->Tickrate) >= 60) {
                array_shift($json->Tickrate);
            }
            while (count($json->Ticktime) >= 60) {
                array_shift($json->Ticktime);
            }

            $query->Connect(MINECRAFT_IP, 25565, 1);
            $json->Info = $query->GetInfo();
            $players = $query->GetPlayers();
            $json->Players = $players ? $players : [];

            $timeOutput = $rcon->Rcon("time query time");
            $cleanTimeStr = preg_replace(
                "/\x{00A7}[0-9A-FK-OR]/iu",
                "",
                $timeOutput,
            );
            if (preg_match("/\d+/", $cleanTimeStr, $timeMatch)) {
                $totalTicks = (int) $timeMatch[0];
                $cleanDay = (int) floor($totalTicks / 24000);
                $cleanTime = $totalTicks % 24000;
                $json->Day = $cleanDay + 1;
                $json->Time = $cleanTime;

                $moonPhases = [
                    "full_moon",
                    "waning_gibbous",
                    "last_quarter",
                    "waning_crescent",
                    "new_moon",
                    "waxing_crescent",
                    "first_quarter",
                    "waxing_gibbous",
                ];
                $json->Moon = $moonPhases[$cleanDay % 8];
            }

            $rainingRaw = $rcon->Rcon(
                'execute if predicate [{"condition":"minecraft:weather_check","raining":true}]',
            );
            $raining = strpos($rainingRaw, "passed") !== false;

            $thunderRaw = $rcon->Rcon(
                'execute if predicate [{"condition":"minecraft:weather_check","thundering":true}]',
            );
            $thundering = strpos($thunderRaw, "passed") !== false;

            $json->Weather = $thundering
                ? "thunder"
                : ($raining
                    ? "rain"
                    : "clear");

            $msptOutput = $rcon->Rcon("mspt");
            $msptLines = preg_split("/\R/", $msptOutput);
            $msptTargetLine = isset($msptLines[1])
                ? $msptLines[1]
                : $msptLines[0];
            $msptClean = preg_replace(
                "/\x{00A7}[0-9A-FK-OR]/iu",
                "",
                $msptTargetLine,
            );
            $msptClean = str_replace("◴ ", "", $msptClean);
            $msptGroups = explode(", ", $msptClean);
            $msptValues = explode("/", $msptGroups[0]);
            $json->Ticktime[] = (float) preg_replace(
                "/[^0-9.]/",
                "",
                $msptValues[0],
            );

            $tpsRaw = $rcon->Rcon("tps");
            $tpsClean = preg_replace("/\x{00A7}[0-9A-FK-OR]/iu", "", $tpsRaw);
            $tpsMatch = explode(": ", $tpsClean);
            if (isset($tpsMatch[1])) {
                $tpsValues = explode(", ", $tpsMatch[1]);
                $tps5s = preg_replace("/[^0-9.]/", "", $tpsValues[0]);
                $json->Tickrate[] = (float) $tps5s;
            } else {
                $json->Tickrate[] = 20.0;
            }

            $json->Updated = time();

            file_put_contents($txtFile, 1, LOCK_EX);
            file_put_contents($jsonFile, json_encode($json), LOCK_EX);
        }
    } catch (Throwable $e) {
        $rcon->Disconnect();
        if (file_exists($txtFile)) {
            unlink($txtFile);
        }
        file_put_contents($jsonFile, "", LOCK_EX);

        error_log($e->getMessage());

        sleep(5);
    }
}
