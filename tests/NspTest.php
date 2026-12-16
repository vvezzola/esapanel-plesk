<?php

/**
 * An Esapanel with two subscriptions linked to Plesk: 100 with NSP (Plesk subscription 1), 101 with CSP only (Plesk
 * subscription 2); Plesk with two domains in the first and one in the second.
 *
 * @return array{store: Modules_Esapanel_Store, esapanel: FakeEsapanel, plesk: FakePlesk, nsp: Modules_Esapanel_Nsp, id: string}
 */
function nsp_setup(): array
{
    $store = new Modules_Esapanel_Store([]);
    $esapanel = new FakeEsapanel();
    $connections = new Modules_Esapanel_Connections($store, $esapanel);
    $id = $connections->connect('https://panel.example.com', 'key')['id'];
    $store->set('plans.' . $id, [6 => ['nsp.dns'], 3 => ['csp.syslog']]);
    $store->set('map.' . $id, ['subscriptions' => [
        1 => ['id' => 100, 'plan' => 6, 'label' => 'rossi.example', 'suspended_by_us' => false, 'gone' => false],
        2 => ['id' => 101, 'plan' => 3, 'label' => 'csp.example', 'suspended_by_us' => false, 'gone' => false],
    ]]);
    $esapanel->subscriptions[100] = ['id' => 100, 'status' => 'active', 'external_ref' => 'a', 'label' => 'rossi.example', 'customer_id' => 5, 'service_plan' => ['id' => 6]];
    $esapanel->subscriptions[101] = ['id' => 101, 'status' => 'active', 'external_ref' => 'b', 'label' => 'csp.example', 'customer_id' => 5, 'service_plan' => ['id' => 3]];
    $plesk = new FakePlesk();
    $plesk->acl = ['192.0.2.1'];
    $plesk->add('rossi.example', 1);
    $plesk->add('shop.rossi.example', 1);
    $plesk->add('csp.example', 2);

    return ['store' => $store, 'esapanel' => $esapanel, 'plesk' => $plesk, 'nsp' => new Modules_Esapanel_Nsp($store, $connections), 'id' => $id];
}

/**
 * @param  array<string, mixed>  $s
 * @return list<string>
 */
function zone_puts(array $s): array
{
    return array_values(array_filter($s['esapanel']->calls, function (string $call) {
        return strpos($call, 'PUT ') === 0 && substr($call, -6) === '/zones';
    }));
}

function test_nsp_does_nothing_until_it_is_activated(): void
{
    $s = nsp_setup();
    $s['nsp']->choose($s['id'], ['rossi.example'], false);

    same(null, $s['nsp']->run($s['id'], $s['plesk']));
    same([], $s['esapanel']->calls === [] ? [] : zone_puts($s));
    same(['192.0.2.1'], $s['plesk']->acl);
}

function test_activating_allows_the_transfer_and_puts_no_domain_on_the_secondary(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk']);

    same([], zone_puts($s));
    same(['192.0.2.1', '198.51.100.53'], $s['plesk']->acl);
    same(['198.51.100.53'], $s['nsp']->state($s['id'])['acl_added']);
    same('ns2.example.net', $s['nsp']->state($s['id'])['secondary']['name_server']);
}

function test_the_chosen_domains_of_the_subscriptions_with_nsp_are_sent(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['shop.rossi.example', 'rossi.example', 'csp.example'], false);
    $report = $s['nsp']->run($s['id'], $s['plesk']);

    same(1, $report['sent']);
    same(['zones' => ['rossi.example', 'shop.rossi.example'], 'addresses' => ['203.0.113.10']], $s['esapanel']->zones[100]);
    same(false, isset($s['esapanel']->zones[101]), 'a subscription without NSP gets nothing');
}

function test_the_same_list_is_sent_again_only_after_a_day(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);

    same(0, $s['nsp']->run($s['id'], $s['plesk'], 1060)['sent']);
    same(1, $s['nsp']->run($s['id'], $s['plesk'], 1000 + Modules_Esapanel_Nsp::RESEND_AFTER)['sent']);
}

function test_a_domain_no_longer_chosen_or_deleted_in_plesk_leaves_the_list(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example', 'shop.rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);

    unset($s['plesk']->domains['shop.rossi.example']);
    $s['nsp']->run($s['id'], $s['plesk'], 1060);
    same(['rossi.example'], $s['esapanel']->zones[100]['zones']);

    $s['nsp']->choose($s['id'], [], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1120);
    same([], $s['esapanel']->zones[100]['zones'], 'the empty list switches the zones off');
}

function test_new_domains_are_chosen_by_themselves_only_when_asked(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->add('new.rossi.example', 1);
    $s['nsp']->run($s['id'], $s['plesk'], 1060);

    same([], zone_puts($s), 'off: the new domain waits for the administrator');

    $s['nsp']->choose($s['id'], [], true);
    $s['plesk']->add('newer.rossi.example', 1);
    $s['nsp']->run($s['id'], $s['plesk'], 1120);

    same(['newer.rossi.example'], $s['esapanel']->zones[100]['zones'], 'on: only the domains that appear afterwards');
}

function test_when_plesk_cannot_be_read_nothing_is_sent(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);
    $s['plesk']->broken = true;

    fails(function () use ($s) {
        $s['nsp']->run($s['id'], $s['plesk']);
    }, 'broken');
    same([], zone_puts($s));
}

function test_the_zones_refused_by_the_esapanel_are_kept_for_the_page(): void
{
    $s = nsp_setup();
    $s['esapanel']->taken = ['shop.rossi.example'];
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example', 'shop.rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk']);

    same([['zone' => 'shop.rossi.example', 'reason' => 'another primary has it']], $s['nsp']->state($s['id'])['results'][100]['refused']);
}

function test_a_list_with_refused_zones_is_sent_again_after_15_minutes(): void
{
    $s = nsp_setup();
    $s['esapanel']->taken = ['shop.rossi.example'];
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example', 'shop.rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['esapanel']->taken = [];

    same(0, $s['nsp']->run($s['id'], $s['plesk'], 1060)['sent']);
    same(1, $s['nsp']->run($s['id'], $s['plesk'], 1000 + Modules_Esapanel_Nsp::RETRY_REFUSED)['sent']);
    same([], $s['nsp']->state($s['id'])['results'][100]['refused']);
    same(0, $s['nsp']->run($s['id'], $s['plesk'], 1000 + 2 * Modules_Esapanel_Nsp::RETRY_REFUSED)['sent'], 'accepted: once a day again');
}

function test_a_changed_address_sends_the_list_again(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['plesk']->domains['rossi.example']['address'] = '203.0.113.20';

    same(1, $s['nsp']->run($s['id'], $s['plesk'], 1060)['sent']);
    same(['203.0.113.20'], $s['esapanel']->zones[100]['addresses']);
}

function test_saving_the_choice_sends_the_lists_again_even_unchanged(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);

    same(1, $s['nsp']->run($s['id'], $s['plesk'], 1060)['sent']);
}

function test_the_plans_read_from_the_esapanel_tell_which_subscriptions_have_nsp(): void
{
    $s = nsp_setup();
    $s['esapanel']->plans = [
        ['id' => 6, 'label' => 'DNS', 'type' => 'client', 'services' => [['code' => 'nsp.dns', 'limits' => []]]],
        ['id' => 3, 'label' => 'Syslog', 'type' => 'client', 'services' => [['code' => 'csp.syslog', 'limits' => []]]],
    ];
    $client = (new Modules_Esapanel_Connections($s['store'], $s['esapanel']))->client($s['id']);
    Modules_Esapanel_Runner::rememberPlans($s['store'], $s['id'], $client->call('GET', 'plans'));

    same([1 => ['id' => 100, 'label' => 'rossi.example']], $s['nsp']->subscriptions($s['id']));
}

function test_a_subscription_that_loses_nsp_gets_an_empty_list_once(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['store']->set('plans.' . $s['id'], [6 => ['csp.syslog'], 3 => ['csp.syslog']]);

    $s['nsp']->run($s['id'], $s['plesk'], 1060);
    same([], $s['esapanel']->zones[100]['zones']);
    $s['nsp']->run($s['id'], $s['plesk'], 1120 + Modules_Esapanel_Nsp::RESEND_AFTER);
    same(2, count(zone_puts($s)), 'not again');
}

function test_switching_off_with_withdraw_empties_the_lists_and_removes_only_the_addresses_added(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk']);
    $s['nsp']->deactivate($s['id'], true, $s['plesk']);

    same([], $s['esapanel']->zones[100]['zones']);
    same(['192.0.2.1'], $s['plesk']->acl);
    same(false, $s['nsp']->state($s['id'])['active']);
}

function test_switching_off_and_leaving_the_zones_sends_nothing(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example'], false);
    $s['nsp']->run($s['id'], $s['plesk']);
    $s['nsp']->deactivate($s['id'], false, $s['plesk']);

    same(1, count(zone_puts($s)));
    same(['rossi.example'], $s['esapanel']->zones[100]['zones']);
    same(['192.0.2.1'], $s['plesk']->acl);
}

function test_activating_again_after_a_pause_puts_back_the_domains_chosen_before(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], ['rossi.example', 'gone.example'], false);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['nsp']->deactivate($s['id'], true, $s['plesk']);

    same(['rossi.example'], $s['nsp']->chosenBefore($s['id'], $s['plesk']->domains()), 'only those still in Plesk, for the page');

    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1060);
    same(['rossi.example'], $s['esapanel']->zones[100]['zones']);
}

function test_with_auto_add_the_domains_created_during_a_pause_go_on_the_secondary_when_activated_again(): void
{
    $s = nsp_setup();
    $s['nsp']->activate($s['id']);
    $s['nsp']->choose($s['id'], [], true);
    $s['nsp']->run($s['id'], $s['plesk'], 1000);
    $s['nsp']->deactivate($s['id'], false, $s['plesk']);
    $s['plesk']->add('paused.rossi.example', 1);

    $s['nsp']->activate($s['id']);
    $s['nsp']->run($s['id'], $s['plesk'], 1060);

    same(['paused.rossi.example'], $s['esapanel']->zones[100]['zones'], 'the domains there before the pause stay unchosen');
}
