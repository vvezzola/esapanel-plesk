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
                'nsp_active' => (new Modules_Esapanel_Nsp($this->store, $this->connections))->state($id)['active'],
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
            Modules_Esapanel_Runner::rememberPlans($this->store, $id, $esapanelPlans);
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

        if ((new Modules_Esapanel_Nsp($this->store, $this->connections))->state($id)['active']) {
            $this->_status->addMessage('warning', $this->lmsg('nspFirst'));
            $this->_helper->redirector('nsp', 'index', null, ['id' => $id]);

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

    /**
     * NSP: activate it, choose the domains for the secondary, see their state.
     */
    public function nspAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');
        $nsp = new Modules_Esapanel_Nsp($this->store, $this->connections);

        try {
            $connection = $this->connections->find($id);

            if (! $nsp->offered($id)) {
                throw new Modules_Esapanel_Exception($this->lmsg('nspNotOffered'));
            }
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('error', $exception->getMessage());
            $this->_helper->redirector('index');

            return;
        }

        $this->view->pageTitle = $this->lmsg('nspTitle', ['url' => $connection['url']]);
        $this->view->id = $id;
        $state = $nsp->state($id);
        $this->view->state = $state;

        if (! $state['active']) {
            // Activated again after a pause: the page says which choices come back before they do.
            try {
                $chosenBefore = $state['chosen'] === [] ? [] : $nsp->chosenBefore($id, (new Modules_Esapanel_Plesk())->domains());
            } catch (Modules_Esapanel_Exception $exception) {
                $chosenBefore = array_keys($state['chosen']);
            }

            $this->view->chosenBefore = $chosenBefore;
            $form = new pm_Form_Simple();
            $form->addControlButtons(['sendTitle' => $this->lmsg('activate'), 'cancelLink' => pm_Context::getBaseUrl()]);

            if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
                try {
                    Modules_Esapanel_Runner::withNspLock(function () use ($nsp, $id) {
                        $nsp->activate($id);
                    });
                    $this->_status->addMessage('info', $this->lmsg($chosenBefore === [] && ! $state['auto_add'] ? 'nspActivated' : 'nspReactivated'));
                    $this->_helper->redirector('nsp', 'index', null, ['id' => $id]);
                } catch (Modules_Esapanel_Exception $exception) {
                    $this->_status->addMessage('error', $exception->getMessage());
                }
            }

            $this->view->form = $form;

            return;
        }

        $plesk = new Modules_Esapanel_Plesk();
        $subscriptions = $nsp->subscriptions($id);

        try {
            $domains = $nsp->eligible($id, $plesk->domains());
        } catch (Modules_Esapanel_Exception $exception) {
            $this->_status->addMessage('error', $exception->getMessage());
            $domains = [];
        }

        $options = [];

        foreach ($domains as $name => $domain) {
            $options[$name] = $name . ' · ' . $subscriptions[$domain['webspace_id']]['label'];
        }

        $form = new pm_Form_Simple();
        $form->addElement('multiCheckbox', 'domains', [
            'label' => $this->lmsg('nspDomains'),
            'multiOptions' => $options,
            'value' => array_values(array_intersect(array_keys($options), array_keys($state['chosen']))),
        ]);
        $form->addElement('checkbox', 'auto_add', ['label' => $this->lmsg('nspAutoAdd'), 'description' => $this->lmsg('nspAutoAddHint'), 'value' => $state['auto_add']]);
        $form->addControlButtons(['sendTitle' => $this->lmsg('save'), 'cancelLink' => pm_Context::getBaseUrl()]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            // The choices of domains not shown now (another subscription, a zone switched off) stay as they were.
            try {
                Modules_Esapanel_Runner::withNspLock(function () use ($nsp, $id, $options, $form) {
                    // Read again under the lock: a run may have chosen new domains by themselves meanwhile.
                    $kept = array_diff(array_keys($nsp->state($id)['chosen']), array_keys($options));
                    $nsp->choose($id, array_merge($kept, array_values((array) $form->getValue('domains'))), (bool) $form->getValue('auto_add'));
                });
                Modules_Esapanel_Runner::runNsp(true);
                $this->_status->addMessage('info', $this->lmsg('nspSaved'));
                $this->_helper->redirector('nsp', 'index', null, ['id' => $id]);
            } catch (Modules_Esapanel_Exception $exception) {
                $this->_status->addMessage('error', $exception->getMessage());
            }
        }

        // The state of each zone on the secondary, and the zones without the name server of the secondary.
        $zones = [];

        try {
            $client = $this->connections->client($id);
        } catch (Modules_Esapanel_Exception $exception) {
            // Without the key the states are not read; the choice of the domains stays possible.
            $this->_status->addMessage('warning', $exception->getMessage());
            $client = null;
        }

        foreach ($client === null ? [] : $subscriptions as $subscription) {
            try {
                foreach ((array) ($client->call('GET', 'subscriptions/' . $subscription['id'] . '/nsp/secondary/zones')['zones'] ?? []) as $zone) {
                    $zones[(string) $zone['zone']] = $zone;
                }
            } catch (Modules_Esapanel_Exception $exception) {
                $this->_status->addMessage('warning', $subscription['label'] . ': ' . $exception->getMessage());
            }
        }

        $chosen = array_intersect_key($domains, $state['chosen']);
        $nameServer = $state['secondary']['name_server'] ?? '';
        $withoutNs = [];

        if ($nameServer !== '' && $chosen !== []) {
            try {
                foreach ($plesk->nameServers($chosen) as $name => $servers) {
                    if (! in_array(strtolower($nameServer), $servers, true)) {
                        $withoutNs[] = $name;
                    }
                }
            } catch (Modules_Esapanel_Exception $exception) {
                $this->_status->addMessage('warning', $exception->getMessage());
            }
        }

        $this->view->form = $form;
        $this->view->chosen = $chosen;
        $this->view->zones = $zones;
        $this->view->nameServer = $nameServer;
        $this->view->withoutNs = $withoutNs;
        $this->view->hasSubscriptions = $subscriptions !== [];
    }

    /**
     * Switch NSP off: leave the zones on the secondary until their expiry, or withdraw them.
     */
    public function nspOffAction(): void
    {
        $id = (string) $this->getRequest()->getParam('id');
        $nsp = new Modules_Esapanel_Nsp($this->store, $this->connections);
        $form = new pm_Form_Simple();
        $form->addElement('radio', 'zones', [
            'label' => $this->lmsg('nspOffZones'),
            'multiOptions' => ['leave' => $this->lmsg('nspOffLeave'), 'withdraw' => $this->lmsg('nspOffWithdraw')],
            'value' => 'leave',
        ]);
        $form->addControlButtons(['sendTitle' => $this->lmsg('deactivate'), 'cancelLink' => pm_Context::getActionUrl('index', 'nsp') . '?id=' . rawurlencode($id)]);

        if ($this->getRequest()->isPost() && $form->isValid($this->getRequest()->getPost())) {
            try {
                Modules_Esapanel_Runner::withNspLock(function () use ($nsp, $id, $form) {
                    $nsp->deactivate($id, $form->getValue('zones') === 'withdraw', new Modules_Esapanel_Plesk());
                });
                $this->_status->addMessage('info', $this->lmsg('nspDeactivated'));
                $this->_helper->redirector('index');
            } catch (Modules_Esapanel_Exception $exception) {
                $this->_status->addMessage('error', $exception->getMessage());
            }
        }

        $this->view->pageTitle = $this->lmsg('nspOffTitle');
        $this->view->form = $form;
    }
}
