<?php

if (php_sapi_name() != "cli") {
    exit();
}

declare(ticks=1);

$jsonFile = __DIR__ . "/terraria.json";

function shutdown()
{
    global $jsonFile;
    file_put_contents($jsonFile, "", LOCK_EX);
    exit();
}

register_shutdown_function("shutdown");
pcntl_signal(SIGINT, "shutdown");
pcntl_signal(SIGTERM, "shutdown");

date_default_timezone_set("UTC");
error_reporting(E_ALL);
ini_set("log_errors", 1);
ini_set("error_log", __DIR__ . "/terraria.log");

require __DIR__ . "/configuration.php";

$context = stream_context_create([
    "http" => [
        "timeout" => 1,
    ],
]);

while (true) {
    time_sleep_until(time() + 1);
    $status = @file_get_contents(
        "http://" . TERRARIA_IP . ":7878/status?players=true",
        false,
        $context,
    );
    if ($status !== false && $status !== "") {
        file_put_contents($jsonFile, $status, LOCK_EX);
    } else {
        file_put_contents($jsonFile, "", LOCK_EX);
    }
}
