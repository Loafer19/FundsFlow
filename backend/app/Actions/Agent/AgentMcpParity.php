<?php

namespace App\Actions\Agent;

/**
 * Parity between the MCP 2.0 server and the in-app assistant (inspired by TaleLog's MCP_PARITY).
 * Each MCP tool maps to the in-app agent tools that cover the same capability; MCP_EXEMPT gives the
 * reason when a capability is intentionally not in the chat (files, account export, webhooks).
 */
final class AgentMcpParity
{
    public const MCP_PARITY = [
        'get_me' => ['get_me'],
        'get_bootstrap' => ['list_tags', 'list_transaction_types', 'list_transactions', 'list_budgets', 'list_recurring'],
        'list_tags' => ['list_tags', 'show_tags'],
        'create_tag' => ['create_tag', 'create_tags'],
        'update_tag' => ['update_tag', 'rename_tags'],
        'delete_tag' => ['delete_tag'],
        'restore_tag' => ['restore_tag'],
        'get_tag_balances' => ['list_tags', 'list_dashboard_cards'],
        'get_tag_breakdown' => ['period_summary', 'compare_periods', 'send_chart'],
        'list_transactions' => ['list_transactions', 'list_recent_transactions', 'show_recent'],
        'get_transaction' => ['list_transactions'],
        'create_transaction' => ['create_transaction'],
        'create_transactions' => ['create_transaction', 'commit_import'],
        'update_transaction' => ['update_transaction'],
        'update_transactions' => ['update_transaction'],
        'delete_transaction' => ['delete_transaction'],
        'delete_transactions' => ['delete_transaction'],
        'get_period_summary' => ['period_summary', 'show_month', 'compare_periods'],
        'analyze_transaction_type' => ['analyze_transaction_type'],
        'list_transaction_types' => ['list_transaction_types'],
        'create_transaction_type' => ['create_transaction_types'],
        'update_transaction_type' => ['update_transaction_type'],
        'delete_transaction_type' => ['archive_transaction_type'],
        'restore_transaction_type' => [],
        'list_budgets' => ['list_budgets', 'show_budgets', 'budget_status'],
        'create_budget' => ['create_budget'],
        'update_budget' => ['update_budget'],
        'pause_budget' => ['pause_budget'],
        'resume_budget' => ['resume_budget'],
        'delete_budget' => ['delete_budget'],
        'list_recurring' => ['list_recurring', 'show_recurring', 'upcoming_recurring'],
        'create_recurring' => ['create_recurring'],
        'update_recurring' => ['update_recurring'],
        'delete_recurring' => ['delete_recurring'],
        'list_dashboard_cards' => ['list_dashboard_cards'],
        'add_dashboard_card' => ['add_dashboard_card'],
        'update_dashboard_card' => ['update_dashboard_card'],
        'remove_dashboard_card' => ['remove_dashboard_card'],
        'reorder_dashboard_cards' => ['reorder_dashboard_cards'],
        'preview_dashboard_card' => ['preview_dashboard_card'],
        'list_metric_trackers' => ['list_metric_trackers'],
        'create_metric_tracker' => ['create_metric_tracker'],
        'update_metric_tracker' => ['update_metric_tracker'],
        'delete_metric_tracker' => ['delete_metric_tracker'],
        'add_metric_reading' => ['add_metric_reading', 'create_transaction'],
        'delete_metric_reading' => ['delete_metric_reading'],
        'attach_transaction_file' => [],
        'list_transaction_attachments' => [],
        'get_transaction_attachment' => [],
        'delete_transaction_attachment' => [],
        'export_account' => [],
        'get_wallet_webhook_status' => [],
        'update_preferences' => [],
    ];

    public const MCP_EXEMPT = [
        'restore_transaction_type' => 'Archived types are restored on the Types page; the assistant can archive but not unarchive yet.',
        'attach_transaction_file' => 'Files reach a transaction through the chat receipt / document import flow.',
        'list_transaction_attachments' => 'Attachments are viewed in the transaction form.',
        'get_transaction_attachment' => 'Attachments are viewed in the transaction form.',
        'delete_transaction_attachment' => 'Attachments are removed in the transaction form.',
        'export_account' => 'Settings → Backup downloads the export.',
        'get_wallet_webhook_status' => 'Wallet webhook settings are shown in Settings.',
        'update_preferences' => 'Display preferences are changed in Settings.',
    ];
}
