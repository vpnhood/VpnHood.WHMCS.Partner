<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Daily refresh of the VpnHood update check.
 *
 * The check itself lives in modules/widgets/vpnhoodupdates.php, which every
 * VpnHood package ships at that same path; this is only its clock. The daily cron
 * is the one place where waiting a few seconds on github.com costs nobody
 * anything — the dashboard widget then renders what this left behind and never
 * makes a request of its own.
 *
 * Every installed VpnHood addon registers this same hook, on purpose: whichever
 * packages an install has, something winds the clock. The cache TTL makes every
 * call after the first one that day a no-op, so the duplicates cost nothing.
 *
 * Best-effort by design: an install with no outbound access to github.com, or a
 * GitHub outage, must cost nothing but a "check failed" line. The daily cron is
 * never allowed to fail over a version check.
 */
add_hook('DailyCronJob', 1, function () {
    try {
        $check = ROOTDIR . '/modules/widgets/vpnhoodupdates.php';
        if (!is_readable($check)) {
            return;
        }
        require_once $check;
        VpnHoodUpdateCheck::refresh();
    } catch (\Throwable $e) {
        logModuleCall('vpnhood', 'hook.update-check', [], $e->getMessage(), '');
    }
});

/**
 * AfterCronJob: create again each service whose order the Hub did not answer, until the time its
 * first failure set (vpnhoodpartner_scheduleRetry). Only while it is Pending and its invoice is not
 * refunded or cancelled. Its order keeps the same key, so a repeat never buys twice.
 *
 * A try the Hub does not answer ends the run: the next ones would wait for it as long, up to a
 * minute each. The order is random, so one service that always fails does not hold up the others.
 */
function vpnhoodpartnerconfig_createWaitingServices(): void
{
    try {
        $waiting = \WHMCS\Database\Capsule::table('tblcustomfields as f')
            ->join('tblcustomfieldsvalues as v', 'v.fieldid', '=', 'f.id')
            ->join('tblhosting as h', 'h.id', '=', 'v.relid')
            ->leftJoin('tblorders as o', 'o.id', '=', 'h.orderid')
            ->leftJoin('tblinvoices as i', 'i.id', '=', 'o.invoiceid')
            ->where('f.type', 'product')
            ->whereRaw("LOWER(SUBSTRING_INDEX(f.fieldname, '|', 1)) = 'hubretryuntil'")
            ->where('v.value', '>', gmdate('Y-m-d H:i'))
            ->where('h.domainstatus', 'Pending')
            ->whereRaw("COALESCE(i.status, '') NOT IN ('Refunded', 'Cancelled')")
            ->inRandomOrder()->pluck('h.id');
        foreach ($waiting as $serviceId) {
            $result = localAPI('ModuleCreate', ['serviceid' => $serviceId]);
            if (($result['result'] ?? '') === 'success') {
                vpnhoodpartnerconfig_sendWelcomeEmail((int) $serviceId);
            } elseif (vpnhoodpartner_property((int) $serviceId, 'hubRetryUntil') !== '') { // ModuleCreate loaded it
                return; // still no answer: the next cron run tries again
            }
        }
    } catch (\Throwable $e) {
        logActivity('VpnHood Partner Connector: the services waiting for the Hub could not be created: ' . $e->getMessage());
    }
}

/** WHMCS sends a product's welcome email when it creates a paid service itself, but not after ModuleCreate. */
function vpnhoodpartnerconfig_sendWelcomeEmail(int $serviceId): void
{
    $template = (string) \WHMCS\Database\Capsule::table('tblhosting as h')
        ->join('tblproducts as p', 'p.id', '=', 'h.packageid')
        ->join('tblemailtemplates as t', 't.id', '=', 'p.welcomeemail')
        ->where('h.id', $serviceId)->value('t.name');
    if ($template === '') {
        return; // the product has none
    }
    $result = localAPI('SendEmail', ['messagename' => $template, 'id' => $serviceId]);
    if (($result['result'] ?? '') !== 'success') {
        logActivity('VpnHood Partner Connector: the welcome email could not be sent: ' . ($result['message'] ?? 'no reason given')
            . " - Service ID: $serviceId");
    }
}

add_hook('AfterCronJob', 1, 'vpnhoodpartnerconfig_createWaitingServices');

/**
 * Clear Ticket IP Addresses (this addon's option, off while unset): while it is on, WHMCS keeps no
 * IP address on tickets. WHMCS records the client's IP on the message that opens a ticket from the
 * client area (`tbltickets.ipaddress`) and shows it under that message, to the client and in the
 * admin area, and keeps one on each ticket rating (`tblticketfeedback.ip`); no setting turns it
 * off. A ticket's IP is cleared as the ticket opens; the daily cron clears what is left: ratings,
 * which no hook announces, and the tickets stored before. No localAPI command writes either column.
 *
 * The hub package has the same option under its own names (VpnHood.WHMCS,
 * includes/hooks/vpnhood-ticket-ip.php): an install running both loads both files, so a shared
 * function name would stop WHMCS with a redeclaration. Each acts on its own setting.
 */
function vpnhoodpartnerconfig_clearsTicketIps(): bool
{
    return \WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'vpnhoodpartnerconfig')
        ->where('setting', 'ClearTicketIpAddresses')->value('value') === 'on';
}

/** TicketOpen, TicketOpenAdmin: the new ticket keeps no IP. A failure never fails the ticket; the daily run clears it. */
function vpnhoodpartnerconfig_clearOpenedTicketIp(array $vars): void
{
    $ticketId = (int) ($vars['ticketid'] ?? 0);
    try {
        if ($ticketId > 0 && vpnhoodpartnerconfig_clearsTicketIps()) {
            \WHMCS\Database\Capsule::table('tbltickets')->where('id', $ticketId)->update(['ipaddress' => '']);
        }
    } catch (\Throwable $e) {
        logActivity("VpnHood Partner Connector: the IP address of ticket #$ticketId could not be cleared; the daily "
            . 'cron tries again: ' . $e->getMessage());
    }
}

/** DailyCronJob: no ticket and no rating keeps an IP. */
function vpnhoodpartnerconfig_clearStoredTicketIps(): void
{
    try {
        if (!vpnhoodpartnerconfig_clearsTicketIps()) {
            return;
        }
        \WHMCS\Database\Capsule::table('tbltickets')->where('ipaddress', '!=', '')->update(['ipaddress' => '']);
        \WHMCS\Database\Capsule::table('tblticketfeedback')->where('ip', '!=', '')->update(['ip' => '']);
    } catch (\Throwable $e) {
        logActivity('VpnHood Partner Connector: the IP addresses stored on tickets could not be cleared: ' . $e->getMessage());
    }
}

add_hook('TicketOpen', 1, 'vpnhoodpartnerconfig_clearOpenedTicketIp');
add_hook('TicketOpenAdmin', 1, 'vpnhoodpartnerconfig_clearOpenedTicketIp');
add_hook('DailyCronJob', 1, 'vpnhoodpartnerconfig_clearStoredTicketIps');
