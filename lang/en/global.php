<?php

// SPDX-License-Identifier: GPL-3.0-or-later

return [
    'module_name' => 'aFinaFakturoid',

    // Configuration of a connection's client.
    'error_config_contact_email' => 'The connection has no valid technical contact email. Fakturoid requires one in the User-Agent of every request.',
    'remedy_config_contact_email' => 'Enter the technical contact email of the connection (the merchant\'s own address, never a customer\'s), then redeliver.',
    'error_config_app_name' => 'The application name for the User-Agent (http.app_name) is empty or invalid.',
    'remedy_config_app_name' => 'Set cms.settings.aFinaFakturoid.http.app_name to a short name without parentheses, then redeliver.',
    'error_config_base_url' => 'A custom Fakturoid base URL is configured for a live connection.',
    'remedy_config_base_url' => 'Remove http.base_url (it is meant for the fake server), or set http.allow_custom_base_url to true if you really mean it.',
    'error_config_account_slug' => 'The connection has no valid Fakturoid account slug.',
    'remedy_config_account_slug' => 'Enter the account slug (fakturoid:accounts lists the slugs of the credentials), then redeliver.',

    // Fakturoid answers (spec §20.1).
    'error_http_400' => 'Fakturoid refused the request as malformed (HTTP 400).',
    'remedy_http_400' => 'This is a configuration or package problem. Check the User-Agent settings and the package version, then redeliver.',
    'error_http_415' => 'Fakturoid refused the request format (HTTP 415).',
    'remedy_http_415' => 'This is a package problem. Update aFinaFakturoid, then redeliver.',
    'error_access_refused' => 'Fakturoid refused the credentials of the connection.',
    'error_account_blocked' => 'The Fakturoid account is blocked, usually for an unpaid Fakturoid invoice (HTTP 402).',
    'remedy_account_blocked' => 'Settle the account with Fakturoid. Deliveries wait and continue once the account is unblocked.',
    'error_quota_exhausted' => 'The monthly Fakturoid request quota of the connection is used up.',
    'remedy_quota_exhausted' => 'Wait for the next month, change the Fakturoid plan, or set quota.on_exhausted to continue (overage is billed by Fakturoid).',
    'error_rate_limited' => 'Fakturoid\'s request limit for the current window is reached.',
    'error_not_found' => 'Fakturoid does not know the requested record (HTTP 404).',
    'remedy_not_found' => 'The record was deleted in Fakturoid or the account slug is wrong. Check the connection and the record, then redeliver.',
    'error_validation' => 'Fakturoid refused the data (HTTP 422).',
    'remedy_validation' => 'Fix the field named in the error (in the order, the mapping or the settings), then redeliver.',
    'error_policy_refused' => 'Fakturoid refused the request for the account\'s plan or the document\'s state (HTTP 403).',
    'remedy_policy_refused' => 'Read the code in the error, change the account or the document in Fakturoid, then redeliver.',
    'error_plan_upgrade_required' => 'The Fakturoid plan of the account does not include this feature.',
    'remedy_plan_upgrade_required' => 'Upgrade the Fakturoid plan, or turn the feature off for this connection, then redeliver.',
    'error_plan_subject_limit' => 'The Fakturoid plan of the account allows no more contacts (subjects).',
    'remedy_plan_subject_limit' => 'Upgrade the Fakturoid plan or delete unused contacts in Fakturoid, then redeliver.',
    'error_document_locked' => 'The document is locked in Fakturoid.',
    'remedy_document_locked' => 'Unlock the document in Fakturoid if a change is really wanted, or leave it as issued.',
    'error_already_paid' => 'The document is already paid in Fakturoid.',
    'remedy_already_paid' => 'Check the payments of the document in Fakturoid; nothing more is posted automatically.',
    'error_bank_account_missing' => 'The Fakturoid account has no bank account, which documents need.',
    'remedy_bank_account_missing' => 'Add a bank account in Fakturoid (Settings → Bank accounts), then redeliver.',
    'error_transient' => 'Fakturoid could not be reached or failed; the request can be repeated.',
    'error_in_doubt' => 'Fakturoid did not answer a write in time; it may have been applied. It is looked up before anything is sent again.',
    'error_service_unavailable' => 'Fakturoid is unavailable: even a basic read does not answer.',
    'error_pagination_limit' => 'A Fakturoid list has more pages than the client reads at once.',
    'remedy_pagination_limit' => 'Narrow the request (a filter such as updated_since), then redeliver.',
];
