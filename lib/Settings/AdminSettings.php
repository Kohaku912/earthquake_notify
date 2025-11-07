<?php
namespace OCA\EarthquakeNotify\Settings;

use OCP\Settings\ISettings;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IConfig;
use OCP\IL10N;

class AdminSettings implements ISettings {

    private IConfig $config;
    private IL10N $l;
    private const APPID = 'earthquake_notify';

    public function __construct(IConfig $config, IL10N $l) {
        $this->config = $config;
        $this->l = $l;
    }

    public function getForm(): TemplateResponse {
        $regions = json_decode((string)$this->config->getAppValue(self::APPID, 'regions', '[]'), true) ?: [];
        $statuses = json_decode((string)$this->config->getAppValue(self::APPID, 'statuses', '[]'), true) ?: [];

        return new TemplateResponse(
            self::APPID,
            'admin', // templates/admin.php
            [
                'regions' => $regions,
                'statuses' => $statuses,
                'l' => $this->l
            ]
        );
    }

    public function getSection(): string {
        return 'earthquake_notify';
    }

    public function getPriority(): int {
        return 50;
    }

    public function getName(): string {
        return '地震通知設定';
    }
}
