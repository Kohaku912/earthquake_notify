<?php
namespace OCA\EarthquakeNotify\Settings;

use OCP\Settings\IIconSection;
use OCP\IL10N;
use OCP\IURLGenerator;

class AdminSection implements IIconSection {

    private IL10N $l;
    private IURLGenerator $urlGenerator;

    public function __construct(IL10N $l, IURLGenerator $urlGenerator) {
        $this->l = $l;
        $this->urlGenerator = $urlGenerator;
    }

    public function getID(): string {
        return 'earthquake_notify';
    }

    public function getName(): string {
        return $this->l->t('地震通知');
    }

    public function getIcon(): string {
        // アイコンのパスを URL ジェネレータで取得
        return $this->urlGenerator->imagePath('earthquake_notify', 'earthquake_black.svg');
    }

    public function getPriority(): int {
        return 50; // 左メニューの表示順
    }
}
