<?php
namespace OCA\EarthquakeNotify\AppInfo;

use OCP\AppFramework\App;

class Application extends App {
    public const APP_ID = 'earthquake_notify';

    public function __construct(array $urlParams = []) {
        parent::__construct(self::APP_ID, $urlParams);
    }
}
