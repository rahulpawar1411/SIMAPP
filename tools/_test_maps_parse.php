<?php
require dirname(__DIR__) . '/vendor/autoload.php';
use App\Services\MapsLocationParser;
$samples = [
    'https://maps.google.com/?q=19.0760,72.8777',
    'https://www.google.com/maps/@19.0760,72.8777,17z',
    'https://www.google.com/maps/place/Foo/@19.0760,72.8777,17z/data=!3d19.0760!4d72.8777',
    '19.0760, 72.8777',
];
foreach ($samples as $s) {
    echo $s . ' => ' . json_encode(MapsLocationParser::parse($s)) . PHP_EOL;
}
