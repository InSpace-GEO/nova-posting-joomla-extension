<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Core\Runner;

\defined('_JEXEC') or die;

/** Durable key/value settings (the extension's own table in Joomla, an array in tests). */
interface Settings
{
    public const API_BASE = 'api_base';
    public const SITE_ID = 'site_id';
    public const TOKEN = 'token';
    public const WEBHOOK_SECRET = 'webhook_secret';
    public const ENABLED = 'enabled';
    public const CURSOR = 'cursor';
    public const PAUSED_UNTIL = 'paused_until';
    public const LAST_RUN_AT = 'last_run_at';
    public const LAST_RUN_SUMMARY = 'last_run_summary';
    /** Random generation written by every accepted content.ready wake (and the admin "Check deliveries"). */
    public const WAKE_GENERATION = 'wake_generation';
    /** The wake generation whose discovery last reached the end of the feed. Different from WAKE_GENERATION = a wake is pending. */
    public const CONSUMED_GENERATION = 'consumed_generation';
    /** Joomla writer settings: target category, article author, and whether new articles are always drafts. */
    public const CATEGORY_ID = 'category_id';
    public const AUTHOR_ID = 'author_id';
    public const DRAFT_ONLY = 'draft_only';
    public const AUTH_FAILED_AT = 'auth_failed_at';

    public function get(string $key): ?string;

    public function set(string $key, ?string $value): void;
}
