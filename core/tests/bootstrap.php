<?php
// Works with or without Composer: use vendor/autoload.php when present, else the core's own autoloader.
if ( file_exists( __DIR__ . '/../vendor/autoload.php' ) ) {
	require __DIR__ . '/../vendor/autoload.php';
} else {
	require __DIR__ . '/../autoload.php';
}
