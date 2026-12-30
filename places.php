<?php

if (php_sapi_name() != "cli") {
    exit();
}

date_default_timezone_set("UTC");
error_reporting(E_ALL);
ini_set("log_errors", 1);
ini_set("error_log", "places.log");

require __DIR__ . "/configuration.php";

/**
 * Renders a progress bar in the command line.
 *
 * @param int $done The number of items completed.
 * @param int $total The total number of items.
 * @param int $width The width of the progress bar in characters.
 */
function progressBar($done, $total, $width = 50)
{
    if ($total == 0) {
        return; // Avoid division by zero
    }

    $percentage = $done / $total;
    $bar = floor($percentage * $width);

    // Build the progress bar string
    $statusBar = "\r[";
    $statusBar .= str_repeat("=", $bar);
    if ($bar < $width) {
        $statusBar .= ">";
        $statusBar .= str_repeat(" ", $width - $bar - 1);
    } else {
        $statusBar .= "=";
    }

    $disp = number_format($percentage * 100, 0);

    $statusBar .= "] $disp% ($done/$total)";

    echo $statusBar;
    flush();
}

$maxlng = -180;
$maxlat = -90;
$minlng = 180;
$minlat = 90;

$geojson = [
    "type" => "FeatureCollection",
    "features" => [],
];

$offset = 0;
$unique = [];
$sequentialErrors = 0;
$totalErrors = 0;
$totalCheckins = 0;

// $baseMarker = imagecreatefrompng('marker.png');
// imagepalettetotruecolor($baseMarker);
// imagealphablending($baseMarker, true);
// imagesavealpha($baseMarker, true);

$loop = 0;
echo "Fetching check-in data..." . PHP_EOL;

do {
    $res = json_decode(
        file_get_contents(
            "https://api.foursquare.com/v2/users/self/checkins?oauth_token=" .
                FOURSQUARE_SECRET .
                "&v=20200303&limit=250&offset=" .
                $offset,
        ),
    );

    if ($loop === 0 && isset($res->response->checkins->count)) {
        $totalCheckins = $res->response->checkins->count;
    }

    if (isset($res->response->checkins->items)) {
        $currentFetched = min(
            $offset + count($res->response->checkins->items),
            $totalCheckins,
        );
        progressBar($currentFetched, $totalCheckins);
    }

    if ($res->meta->code != 200) {
        ++$sequentialErrors;
        ++$totalErrors;
        if ($sequentialErrors < 10 && $totalErrors < 100) {
            sleep(1);
            continue;
        } else {
            echo PHP_EOL .
                "Exiting due to too many consecutive errors." .
                PHP_EOL;
            exit();
        }
    } else {
        $sequentialErrors = 0;
    }

    if (!isset($res->response->checkins->items)) {
        break;
    }

    foreach ($res->response->checkins->items as $item) {
        if (in_array($item->venue->id, $unique)) {
            continue;
        }
        $unique[] = $item->venue->id;
        $icon = "default";
        if (isset($item->venue->categories[0]->icon)) {
            $iconPrefix = $item->venue->categories[0]->icon->prefix;
            // Use str_starts_with for safety
            if (
                str_starts_with(
                    $iconPrefix,
                    "https://ss3.4sqi.net/img/categories_v2/",
                )
            ) {
                $iconName = substr(
                    $iconPrefix,
                    strlen("https://ss3.4sqi.net/img/categories_v2/"),
                );
                $iconName = str_replace("/", "-", $iconName);
                // Use rtrim to remove any and all trailing underscores or hyphens
                $iconName = rtrim($iconName, "_");
                $icon = rtrim($iconName, "-");
            }
        }
        if (!isset($item->venue->location->formattedAddress)) {
            $item->venue->location->formattedAddress = "";
        }
        $geojson["features"][] = [
            "type" => "Feature",
            "geometry" => [
                "type" => "Point",
                "coordinates" => [
                    $item->venue->location->lng,
                    $item->venue->location->lat,
                ],
            ],
            "properties" => [
                "id" => $item->venue->id,
                "name" => $item->venue->name,
                "icon" => $icon,
                "address" => $item->venue->location->formattedAddress,
            ],
        ];
        if ($item->venue->location->lng > $maxlng) {
            $maxlng = $item->venue->location->lng;
        }
        if ($item->venue->location->lat > $maxlat) {
            $maxlat = $item->venue->location->lat;
        }
        if ($item->venue->location->lng < $minlng) {
            $minlng = $item->venue->location->lng;
        }
        if ($item->venue->location->lat < $minlat) {
            $minlat = $item->venue->location->lat;
        }
    }

    $offset += 250;
    $loop++;
} while (count($res->response->checkins->items) > 0);

echo PHP_EOL;

echo "Processing complete. Saving files..." . PHP_EOL;

// $bounds = array(
//     array(
//         $minlng - ($maxlng - $minlng) * 0.05,
//         $minlat - ($maxlat - $minlat) * 0.05
//     ),
//     array(
//         $maxlng + ($maxlng - $minlng) * 0.05,
//         $maxlat + ($maxlat - $minlat) * 0.05
//     )
// );

file_put_contents("places.geojson", json_encode($geojson));
// file_put_contents('places.js', 'var bounds = ' . json_encode($bounds) . ';');
