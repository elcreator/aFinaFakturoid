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
    'error_config_credentials' => 'The connection has no API client id and secret.',
    'remedy_config_credentials' => 'Enter the client id and secret from Fakturoid (Settings → User account → API access) in the connection, then test it.',
    'error_connection_inactive' => 'The Fakturoid connection is not active, so nothing is sent for it.',
    'remedy_connection_inactive' => 'Fix the connection (new credentials, enable it) and test it; waiting deliveries continue then.',

    // The connection form (spec §5.2).
    'connection_fakturoid' => 'Fakturoid',
    'field_label' => 'Label',
    'field_label_help' => 'A name for this connection in the manager. Optional.',
    'field_account_slug' => 'Account slug',
    'field_account_slug_help' => 'The account part of your Fakturoid address (app.fakturoid.cz/<slug>), the same as the connection\'s account key. fakturoid:accounts lists the slugs your credentials can use.',
    'field_contact_email' => 'Technical contact email',
    'field_contact_email_help' => 'Your own address. Fakturoid requires it in the User-Agent of every request, to contact you about your integration. Never a customer\'s address.',
    'field_client_id' => 'Client ID',
    'field_client_id_help' => 'In Fakturoid: Settings → User account → API access. Create the API client there and copy its Client ID and Client Secret.',
    'field_client_secret' => 'Client Secret',
    'field_client_secret_help' => 'Shown next to the Client ID in Fakturoid (Settings → User account → API access). Stored encrypted.',
    'field_webhook_token' => 'Webhook token',
    'field_webhook_token_help' => 'The value Fakturoid sends with each webhook. Optional: generated when webhooks are installed.',
    'field_vat_payer' => 'VAT payer',
    'field_vat_payer_help' => 'auto reads the VAT mode of the Fakturoid account; yes or no override it.',
    'field_plan' => 'Fakturoid plan',
    'field_plan_help' => 'auto reads the plan and the monthly request limit of the account. Set it when the plan is not recognised. test is for developer test accounts only.',

    // Validation before a save.
    'validate_account_slug' => 'is lower-case letters, digits and dashes, as in your Fakturoid address.',
    'validate_account_slug_fixed' => 'stays :slug, the account key of the connection; create a new connection for another account.',
    'validate_contact_email' => 'is not a valid email address.',
    'validate_plan_test_live' => 'test is for developer test accounts; use it on a test connection only.',

    // The connection check (spec §5.5).
    'check_account_key' => 'The account key of the connection differs from the account slug :slug. Create the connection with the account slug as its account key.',
    'check_not_called' => 'The connection is :status, so Fakturoid is not called for it. Enable it, then test it.',
    'check_missing_client' => 'Enter the client id and secret from Fakturoid (Settings → User account → API access).',
    'check_client_refused' => 'Fakturoid refused the client id and secret. Enter new ones from Settings → User account → API access, then test the connection.',
    'check_reauth_unverified' => 'The client id and secret could not be verified now (:error). The connection still needs new credentials; test it again later.',
    'check_unreachable' => 'Fakturoid did not answer (:error). The connection stays usable and is checked again later.',
    'check_account_slug' => 'These credentials cannot use the Fakturoid account :slug. Run fakturoid:accounts :id to list the slugs they can use.',
    'check_ok' => 'Connected to the Fakturoid account :slug.',
    'check_degraded' => 'Connected to the Fakturoid account :slug, with limits: :codes.',

    // Degraded codes of the check.
    'code_no_bank_account' => 'The Fakturoid account has no bank account; invoices cannot be issued without one. Add one in Fakturoid (Settings → Bank accounts).',
    'code_no_webhooks' => 'The plan has no webhooks (Zdarma). Fakturoid is polled instead, within the monthly request quota.',
    'code_no_pairing' => 'No bank pairing: it needs the plan Na každý den or higher and a bank account with pairing turned on. Bank transfers are then matched by hand in Fakturoid.',
    'code_no_inventory' => 'Inventory items need the plan Na maximum; items.mode sku or items.require_inventory cannot work on this plan.',
    'code_quota_low' => '75 % or more of the monthly Fakturoid request quota is used. Polling slows down to save the rest.',
    'code_quota_exhausted' => 'The monthly Fakturoid request quota is used up. Fakturoid bills the overage; with quota.on_exhausted defer, requests wait for the next month.',
    'code_advance_scenario_unset' => 'Proformas are on, but advance.scenario is not set. The accountant decides it: final_on_payment, tax_document or manual.',
    'code_account_blocked' => 'The Fakturoid account is blocked, usually for an unpaid Fakturoid invoice.',

    // Console.
    'console_no_connection' => 'No Fakturoid connection matches.',
];
