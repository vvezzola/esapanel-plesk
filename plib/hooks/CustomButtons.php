<?php

/**
 * Esapanel in the menu of the administrator of Plesk, under "Links to Additional Services".
 */
class Modules_Esapanel_CustomButtons extends pm_Hook_CustomButtons
{
    /**
     * @return list<array<string, mixed>>
     */
    public function getButtons(): array
    {
        return [[
            'place' => self::PLACE_ADMIN_NAVIGATION,
            'section' => self::SECTION_NAV_ADDITIONAL,
            'title' => 'Esapanel',
            'description' => pm_Locale::lmsg('menuDescription'),
            'icon' => pm_Context::getBaseUrl() . 'images/esapanel-menu.svg',
            'link' => pm_Context::getActionUrl('index', 'index'),
        ]];
    }
}
