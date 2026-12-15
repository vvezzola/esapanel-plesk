<?php

/**
 * The page of the extension for the administrator of Plesk.
 */
class IndexController extends pm_Controller_Action
{
    public function init(): void
    {
        parent::init();

        if (! pm_Session::getClient()->isAdmin()) {
            throw new pm_Exception('Permission denied');
        }

        $this->view->pageTitle = 'Esapanel';
    }

    public function indexAction(): void
    {
        $this->view->version = pm_Context::getModuleInfo()->version;
    }
}
