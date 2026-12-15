<?php

/**
 * The pages of the extension, for the administrator of Plesk only: the Esapanel connected, the service plans linked,
 * the customers waiting for a choice and the access of the customers to the Esapanel.
 */
class IndexController extends pm_Controller_Action
{
    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var Modules_Esapanel_Connections */
    private $connections;

    public function init(): void
    {
        parent::init();

        if (! pm_Session::getClient()->isAdmin()) {
            throw new pm_Exception($this->lmsg('permissionDenied'));
        }

        $this->store = new Modules_Esapanel_Store();
        $this->connections = new Modules_Esapanel_Connections($this->store);
        $this->view->pageTitle = 'Esapanel';
    }

    /**
     * The connections, with the last synchronization of each, and the settings.
     */
    public function indexAction(): void
    {
        $rows = [];

        foreach ($this->connections->all() as $id => $connection) {
            $rows[] = [
                'connection' => $connection,
                'report' => $this->store->get('report.' . $id),
                'links' => count((array) $this->store->get('links.' . $id, [])),
                'pending' => count((new Modules_Esapanel_Sync($this->store, $this->connections))->pending($id)),
            ];
        }

        $settings = (array) $this->store->get('settings', []);
        $form = new pm_Form_Simple();
        $form->addElement('checkbox', 'customer_access', [
            'label' => $this->lmsg('customerAccess'),
            'description' => $this->lmsg('customerAccessHint'),
            'value' => ! empty($settings['customer_access']),
        ]);
        $form->addControlButtons(['cancelHidden' => true, 'sendTitle' => $this->lmsg('save')]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $this->store->set('settings', ['customer_access' => (bool) $form->getValue('customer_access')] + $settings);
            $this->_status->addMessage('info', $this->lmsg('saved'));
            $this->_helper->redirector('index');
        }

        $this->view->rows = $rows;
        $this->view->settingsForm = $form;
        $this->view->version = pm_Context::getModuleInfo()->version;
    }

    /**
     * Connect an Esapanel with the key of an API account of its administrator.
     */
    public function connectAction(): void
    {
        $form = new pm_Form_Simple();
        $form->addElement('text', 'url', ['label' => $this->lmsg('esapanelAddress'), 'description' => $this->lmsg('esapanelAddressHint'), 'required' => true]);
        $form->addElement('password', 'key', ['label' => $this->lmsg('apiKey'), 'description' => $this->lmsg('apiKeyHint'), 'required' => true]);
        $form->addControlButtons(['sendTitle' => $this->lmsg('connect'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            try {
                $connection = $this->connections->connect((string) $form->getValue('url'), (string) $form->getValue('key'));
                $this->_status->addMessage('info', $this->lmsg('connected', ['url' => $connection['url']]));
                $this->_helper->redirector('plans', 'index', null, ['id' => $connection['id']]);
            } catch (Modules_Esapanel_Exception $exception) {
                $this->_status->addMessage('error', $exception->getMessage());
            }
        }

        $this->view->pageTitle = $this->lmsg('connectTitle');
        $this->view->form = $form;
    }

    /**
     * Link the service plans of the administrator of Plesk to the plans of the Esapanel.
     */
    public function plansAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');

        try {
            $connection = $this->connections->find($id);
            $esapanelPlans = $this->connections->client($id)->call('GET', 'plans');
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('error', $exception->getMessage());
            $this->_helper->redirector('index');

            return;
        }

        $options = ['' => $this->lmsg('notLinked')];

        foreach ($esapanelPlans as $plan) {
            if (($plan['type'] ?? '') === 'client') {
                $options[(string) $plan['id']] = (string) $plan['label'];
            }
        }

        $links = (array) $this->store->get('links.' . $id, []);
        $pleskPlans = (new Modules_Esapanel_Plesk())->plans();
        $form = new pm_Form_Simple();

        foreach ($pleskPlans as $guid => $plan) {
            $form->addElement('select', 'plan_' . md5($guid), [
                'label' => $plan['name'],
                'multiOptions' => $options,
                'value' => isset($links[$guid]) ? (string) $links[$guid] : '',
            ]);
        }

        $form->addControlButtons(['sendTitle' => $this->lmsg('save'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $chosen = [];

            foreach ($pleskPlans as $guid => $plan) {
                $value = (string) $form->getValue('plan_' . md5($guid));

                if ($value !== '' && isset($options[$value])) {
                    $chosen[$guid] = (int) $value;
                }
            }

            $this->store->set('links.' . $id, $chosen);
            $this->_status->addMessage('info', $this->lmsg('plansSaved'));
            $this->_helper->redirector('index');
        }

        $this->view->pageTitle = $this->lmsg('plansTitle', ['url' => $connection['url']]);
        $this->view->form = $form;
        $this->view->hasPlans = $pleskPlans !== [];
    }

    /**
     * The customers of Plesk with the email of a customer the Esapanel already has: link or create.
     */
    public function pendingAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');
        $sync = new Modules_Esapanel_Sync($this->store, $this->connections);
        $pending = $sync->pending($id);
        $form = new pm_Form_Simple();

        foreach ($pending as $pleskId => $item) {
            $form->addElement('radio', 'customer_' . (int) $pleskId, [
                'label' => $item['name'] . ' (' . $item['email'] . ')',
                'multiOptions' => [
                    'wait' => $this->lmsg('decideLater'),
                    (string) $item['candidate'] => $this->lmsg('linkTo', ['name' => $item['candidate_name']]),
                    'new' => $this->lmsg('createNew'),
                ],
                'value' => 'wait',
            ]);
        }

        $form->addControlButtons(['sendTitle' => $this->lmsg('save'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            foreach ($pending as $pleskId => $item) {
                $choice = (string) $form->getValue('customer_' . (int) $pleskId);

                if ($choice === 'new' || $choice === (string) $item['candidate']) {
                    $sync->decide($id, (int) $pleskId, $choice === 'new' ? 'new' : (int) $choice);
                }
            }

            $this->_status->addMessage('info', $this->lmsg('choicesSaved'));
            $this->_helper->redirector('index');
        }

        $this->view->pageTitle = $this->lmsg('pendingTitle');
        $this->view->form = $form;
        $this->view->hasPending = $pending !== [];
    }

    /**
     * Synchronize now, instead of waiting for the next run.
     */
    public function syncAction(): void
    {
        $form = new pm_Form_Simple();
        $form->addControlButtons(['sendTitle' => $this->lmsg('syncNow'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $results = Modules_Esapanel_Runner::runAll();
            $this->_status->addMessage($results === null ? 'warning' : 'info', $this->lmsg($results === null ? 'syncBusy' : 'syncDone'));
            $this->_helper->redirector('index');
        }

        $this->view->pageTitle = $this->lmsg('syncNow');
        $this->view->form = $form;
    }

    /**
     * Forget an Esapanel: what was created there stays.
     */
    public function disconnectAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');

        try {
            $connection = $this->connections->find($id);
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_helper->redirector('index');

            return;
        }

        $form = new pm_Form_Simple();
        $form->addControlButtons(['sendTitle' => $this->lmsg('disconnect'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            $this->connections->disconnect($id);
            $this->_status->addMessage('info', $this->lmsg('disconnected', ['url' => $connection['url']]));
            $this->_helper->redirector('index');
        }

        $this->view->pageTitle = $this->lmsg('disconnectTitle', ['url' => $connection['url']]);
        $this->view->form = $form;
    }
}
