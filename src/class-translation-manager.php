<?php
/**
 * Translation Manager class
 *
 * Handles hooking into WordPress translation system and managing
 * AI translations from the Gratis AI Translation service.
 *
 * @package GratisAIPluginTranslations
 */

declare(strict_types=1);

namespace GratisAIPluginTranslations;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Upgrader;

/**
 * Translation Manager class.
 *
 * @since 1.0.0
 */
class Translation_Manager {

    /**
     * Canonical WordPress core textdomain used by the typed server contract.
     *
     * @since 1.0.5
     * @var string
     */
    private const CORE_TEXTDOMAIN = 'wordpress';

    /**
     * Maximum locale count accepted by the server's core batch contract.
     *
     * @since 1.0.5
     * @var int
     */
    private const CORE_BATCH_LOCALE_LIMIT = 20;

    /**
     * Native core domains that together establish complete WordPress coverage.
     *
     * @since 1.0.5
     * @var array<string, string>
     */
    private const CORE_DOMAIN_FILE_PREFIXES = [
        'default'           => '',
        'admin'             => 'admin-',
        'admin-network'     => 'admin-network-',
        'continents-cities' => 'continents-cities-',
    ];

    /**
     * API client instance.
     *
     * @since 1.0.0
     * @var Translation_API_Client
     */
    private Translation_API_Client $api_client;

    /**
     * Locale discovery service.
     *
     * @since 1.0.0
     * @var Locale_Discovery
     */
    private Locale_Discovery $locale_discovery;

    /**
     * Constructor.
     *
     * @since 1.0.0
     * @param Translation_API_Client $api_client       API client instance.
     * @param Locale_Discovery|null  $locale_discovery Locale discovery service.
     */
    public function __construct(Translation_API_Client $api_client, ?Locale_Discovery $locale_discovery = null) {
        $this->api_client       = $api_client;
        $this->locale_discovery = $locale_discovery ?? new Locale_Discovery();
    }

    /**
     * Initialize hooks.
     *
     * @since 1.0.0
     * @return void
     */
    public function init(): void {
        // Hook into translation API to provide AI translations.
        add_filter('translations_api', [$this, 'filter_translations_api'], 20, 3);
        add_filter('translations_api_result', [$this, 'filter_translations_api_result'], 20, 3);

        // Allow WordPress to download packages from the translation server
        // even when it resolves to a private/reserved IP (e.g. local dev).
        // WordPress's SSRF protection blocks private IPs by default.
        add_filter('http_request_host_is_external', [$this, 'allow_translation_server_host'], 10, 2);

        // Note: no upgrader_pre_download hook needed — Traduttore serves static
        // zip files that WordPress's Language_Pack_Upgrader downloads natively.

        // Cron handler for the async cache refresh (scheduled by activate() and
        // on cache-miss). Must be registered before any wp_schedule_single_event()
        // call for this hook so the event always has a handler.
        add_action('sd_ai_lang_packs_refresh_cache', [$this, 'refresh_translations_cache']);

        $this->schedule_stale_refresh();

        // Schedule cleanup of old translation files.
        add_action('sd_ai_lang_packs_cleanup_old_translations', [$this, 'cleanup_old_translations']);

        if (!wp_next_scheduled('sd_ai_lang_packs_cleanup_old_translations')) {
            wp_schedule_event(time(), 'weekly', 'sd_ai_lang_packs_cleanup_old_translations');
        }

        // User-locale hook: when a user saves their profile with a different
        // language, schedule an async translation request for that locale.
        add_action('profile_update', [$this, 'schedule_translation_request_for_user']);
        add_action('user_register', [$this, 'schedule_translation_request_for_user']);
        add_action('sd_ai_lang_packs_request_user_locale', [$this, 'maybe_request_translations_for_user']);
    }

    /**
     * Ensure translation progress is refreshed even when WordPress does not
     * invoke the translations API hook for an extended period.
     *
     * @since 1.0.5
     * @return void
     */
    private function schedule_stale_refresh(): void {
        if (wp_next_scheduled('sd_ai_lang_packs_refresh_cache')) {
            return;
        }

        $last_check = get_site_option('sd_ai_lang_packs_last_check', null);
        $last_check_timestamp = is_string($last_check)
            ? (int) get_gmt_from_date($last_check, 'U')
            : 0;
        if ($last_check_timestamp > time() - HOUR_IN_SECONDS) {
            return;
        }

        wp_schedule_single_event(time() + 5, 'sd_ai_lang_packs_refresh_cache');
    }

    /**
     * Refresh the translations cache (cron handler).
     *
     * Performs the slow per-plugin API/network work off the request path
     * and installs available AI language packs with WordPress's language
     * pack upgrader.
     *
     * @since 1.0.0
     * @return void
     */
    public function refresh_translations_cache(): void {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins      = array_keys(get_plugins());
        $core_version = (string) get_bloginfo('version');
        $core_locales = $this->get_core_translation_locales();
        sort($plugins);

        // Resume from prior chunk state, or start fresh.
        $state = get_site_option('sd_ai_lang_packs_refresh_state', null);
        $is_resume = is_array($state)
            && isset($state['plugins'], $state['offset'])
            && $state['plugins'] === $plugins;

        if ($is_resume && isset($state['core_version']) && $state['core_version'] !== $core_version) {
            // A WordPress update changes the exact core language-pack identity.
            $is_resume = false;
        }
        if ($is_resume && isset($state['core_locales']) && $state['core_locales'] !== $core_locales) {
            // Restart safely when the requested locale set changed mid-refresh.
            $is_resume = false;
        }

        if (!$is_resume) {
            $state = [
                'plugins'        => $plugins,
                'offset'         => 0,
                'core_version'   => $core_version,
                'core_locales'   => $core_locales,
                'core_offset'    => 0,
                'entries'        => [],
                'pending'        => 0,
                'plugin_pending' => 0,
                'core_pending'   => 0,
                'started_at'     => current_time('mysql'),
            ];
        } else {
            // Old plugin-only refresh states remain resumable after this upgrade.
            $state['core_version']   = $state['core_version'] ?? $core_version;
            $state['core_locales']   = $state['core_locales'] ?? $core_locales;
            $state['core_offset']    = (int) ($state['core_offset'] ?? 0);
            $state['entries']        = is_array($state['entries'] ?? null) ? $state['entries'] : [];
            $state['pending']        = (int) ($state['pending'] ?? 0);
            $state['plugin_pending'] = (int) ($state['plugin_pending'] ?? $state['pending']);
            $state['core_pending']   = (int) ($state['core_pending'] ?? 0);
        }

        /**
         * Filter the chunk size for the refresh cron.
         *
         * Each cron event processes this many plugins, then reschedules
         * itself if more remain. Keep low enough that one batch finishes
         * well under PHP's max_execution_time.
         *
         * @since 1.2.0
         * @param int $chunk_size Default 25.
         */
        $chunk_size = (int) apply_filters('sd_ai_lang_packs_refresh_chunk_size', 25);
        $chunk_size = max(1, min(100, $chunk_size));

        if ($state['offset'] < count($plugins)) {
            $slice = array_slice($plugins, $state['offset'], $chunk_size);
            $this->process_refresh_chunk($slice, $state);

            $state['offset'] += count($slice);
            update_site_option('sd_ai_lang_packs_refresh_state', $state);
            wp_schedule_single_event(time() + 1, 'sd_ai_lang_packs_refresh_cache');
            return;
        }

        if ($state['core_offset'] < count($state['core_locales'])) {
            $slice = array_slice(
                $state['core_locales'],
                $state['core_offset'],
                self::CORE_BATCH_LOCALE_LIMIT
            );
            $this->process_core_refresh_chunk($slice, (string) $state['core_version'], $state);

            $state['core_offset'] += count($slice);
            update_site_option('sd_ai_lang_packs_refresh_state', $state);
            wp_schedule_single_event(time() + 1, 'sd_ai_lang_packs_refresh_cache');
            return;
        }

        $this->finalize_refresh($state);
    }

    /**
     * Process one chunk of plugins via the batch endpoint.
     *
     * @since 1.2.0
     * @param array $plugin_files Plugin file paths to process this chunk.
     * @param array &$state        Refresh state (entries / pending mutated).
     * @return void
     */
    private function process_refresh_chunk(array $plugin_files, array &$state): void {
        $all_plugins = get_plugins();
        $installed    = wp_get_installed_translations('plugins');
        $available    = $this->get_available_translations_map();
        $site_locales = $this->get_site_locales();

        // Build the per-chunk request: textdomain → {version, slug, file}.
        // Track every locale needed across the chunk so we can send a single
        // request with the union of locales.
        $batch        = [];   // textdomain => ['textdomain'=>..., 'version'=>...]
        $needed_map   = [];   // textdomain => locales[]
        $slug_map     = [];   // textdomain => slug
        $version_map  = [];   // textdomain => version
        $locale_union = [];

        foreach ($plugin_files as $plugin_file) {
            $plugin_data = $all_plugins[$plugin_file] ?? null;
            if (!$plugin_data) {
                continue;
            }
            $textdomain = $this->get_plugin_textdomain((string) $plugin_file, $plugin_data);

            // Compute slug before get_needed_translations() so it can be passed
            // to has_official_translation() for the slug-keyed $available map.
            $slug = dirname((string) $plugin_file);
            if ('.' === $slug || '' === $slug) {
                // Single-file plugin (e.g. hello.php) — dirname returns '.'.
                // Derive slug from the filename without extension.
                $slug = sanitize_title(basename((string) $plugin_file, '.php'));
            }

            $needed = $this->get_needed_translations($textdomain, $slug, $installed, $available, $site_locales);
            if (empty($needed)) {
                continue;
            }

            $version = $plugin_data['Version'] ?? '1.0.0';

            /**
             * Filter whether a plugin may be listed in requests to the service.
             *
             * Defaults to WordPress.org-hosted plugins only (no Update URI), so
             * private or custom plugin names are never sent.
             *
             * @since 1.0.5
             * @param bool   $send        Whether to include the plugin.
             * @param string $textdomain  Plugin text domain.
             * @param array  $plugin_data Plugin header data.
             */
            if (!apply_filters('sd_ai_lang_packs_request_plugins', 'wporg' === $this->get_plugin_source($plugin_data), $textdomain, $plugin_data)) {
                continue;
            }

            $batch[$textdomain]       = [
                'textdomain' => $textdomain,
                'version'    => $version,
                'wporg'      => true,
            ];
            $needed_map[$textdomain]  = $needed;
            $slug_map[$textdomain]    = $slug;
            $version_map[$textdomain] = $version;
            $locale_union             = array_merge($locale_union, $needed);
        }

        if (empty($batch)) {
            return;
        }

        $locale_union = array_slice(array_values(array_unique($locale_union)), 0, 20);
        $response = $this->api_client->batch_check_translations(array_values($batch), $locale_union);

        if (is_wp_error($response)) {
            // Soft-fail: count everything as pending so the user sees activity.
            foreach ($needed_map as $td => $locales) {
                $this->record_pending($state, 'plugin', count($locales));
            }
            return;
        }

        $results = $response['results'] ?? [];
        $queued  = $response['queued'] ?? ($response['requested'] ?? []);
        $this->record_pending(
            $state,
            'plugin',
            is_countable($queued) ? count($queued) : (int) ($response['queue_length'] ?? 0)
        );

        foreach ($results as $result_key => $by_locale) {
            // Current servers namespace result keys by target type (for example,
            // "plugin:akismet"). Continue accepting the legacy plain-textdomain
            // shape so clients remain compatible during rolling upgrades.
            $textdomain = 0 === strpos($result_key, 'plugin:')
                ? substr($result_key, strlen('plugin:'))
                : $result_key;

            if (!isset($needed_map[$textdomain])) {
                continue;
            }
            if (!is_array($by_locale)) {
                continue;
            }
            foreach ($by_locale as $locale => $entry) {
                // Only count locales the client actually wants for this plugin.
                if (!in_array($locale, $needed_map[$textdomain], true) || !is_array($entry)) {
                    continue;
                }
                if (in_array($entry['status'] ?? '', ['requested', 'pending', 'processing'], true)) {
                    $this->record_pending($state, 'plugin');
                    continue;
                }
                if (empty($entry['package_url'])) {
                    continue;
                }
                $state['entries'][] = [
                    'type'       => 'plugin',
                    'slug'       => $slug_map[$textdomain],
                    'textdomain' => $textdomain,
                    'language'   => $locale,
                    'version'    => $version_map[$textdomain],
                    'updated'    => $entry['updated'] ?? current_time('mysql'),
                    'package'    => $entry['package_url'],
                    'autoupdate' => true,
                    'source'     => 'sd-ai-lang-pack',
                ];
            }
        }
    }

    /**
     * Process one bounded core locale chunk through the typed core contract.
     *
     * Core coverage spans several WordPress domains. The server imports and
     * compares those domains together, so this client intentionally does not
     * treat one local PO file or a single update entry as proof of completeness.
     *
     * @since 1.0.5
     * @param array<int, string> $locales Exact non-English locales to check.
     * @param string             $version Exact installed WordPress version.
     * @param array              $state   Refresh state (entries / pending mutated).
     * @return void
     */
    private function process_core_refresh_chunk(array $locales, string $version, array &$state): void {
        if (empty($locales) || '' === $version) {
            return;
        }

        $response = $this->api_client->batch_check_translations(
            [],
            $locales,
            ['version' => $version]
        );

        if (is_wp_error($response)) {
            // An unavailable or old server must not block plugin processing.
            $this->record_pending($state, 'core', count($locales));
            return;
        }

        $results      = $response['results'] ?? [];
        $core_results = is_array($results) ? ($results['core:' . self::CORE_TEXTDOMAIN] ?? null) : null;

        if (!is_array($core_results)) {
            // Old servers ignore the optional core object. This is unsupported,
            // not queued work: preserve existing results and retry on a later scan
            // without reporting jobs that the server never created.
            return;
        }

        foreach ($locales as $locale) {
            $entry = $core_results[$locale] ?? null;
            if (!is_array($entry)) {
                $this->record_pending($state, 'core');
                continue;
            }

            if (in_array($entry['status'] ?? '', ['requested', 'pending', 'processing', 'retrying', 'error'], true)) {
                $this->record_pending($state, 'core');
                continue;
            }

            if (empty($entry['package_url'])) {
                continue;
            }

            $state['entries'][] = [
                'type'       => 'core',
                'slug'       => self::CORE_TEXTDOMAIN,
                'textdomain' => self::CORE_TEXTDOMAIN,
                'language'   => $locale,
                'version'    => $version,
                'updated'    => $entry['updated'] ?? current_time('mysql'),
                'package'    => $entry['package_url'],
                'autoupdate' => true,
                'source'     => 'sd-ai-lang-pack',
            ];
        }
    }

    /**
     * Record pending work in the total and type-specific refresh counters.
     *
     * @since 1.0.5
     * @param array  $state Refresh state (pending counters mutated).
     * @param string $type  Target type.
     * @param int    $count Number of pending targets.
     * @return void
     */
    private function record_pending(array &$state, string $type, int $count = 1): void {
        if ($count <= 0) {
            return;
        }

        $state['pending'] = (int) ($state['pending'] ?? 0) + $count;
        $key              = 'core' === $type ? 'core_pending' : 'plugin_pending';
        $state[$key]      = (int) ($state[$key] ?? 0) + $count;
    }

    /**
     * Persist final cache + stats and clear the chunk state.
     *
     * The translations cache is only written when the refresh is fully
     * complete (pending === 0). While translations are still being generated
     * on the server, we update the stats counters so the status page stays
     * accurate, but we leave the existing cache in place rather than
     * replacing it with an incomplete snapshot that would cause already-available
     * packages to disappear until the next successful full refresh.
     *
     * @since 1.2.0
     * @param array $state Completed refresh state.
     * @return void
     */
    private function finalize_refresh(array $state): void {
        $entries        = $state['entries'] ?? [];
        $pending        = (int) ($state['pending'] ?? 0);
        $checked        = count($state['plugins'] ?? []);
        $core_checked   = min((int) ($state['core_offset'] ?? 0), count($state['core_locales'] ?? []));
        $plugin_pending = (int) ($state['plugin_pending'] ?? $pending);
        $core_pending   = (int) ($state['core_pending'] ?? 0);

        $installed_entries = get_site_option('sd_ai_lang_packs_installed_translations', []);
        $installed_entries = is_array($installed_entries) ? $installed_entries : [];

        if (!empty($entries) && is_array($entries)) {
            $this->install_translation_packages($entries);
            $installed_entries = $this->merge_translation_entries($installed_entries, $entries);
        }

        if (!empty($installed_entries)) {
            update_site_option('sd_ai_lang_packs_installed_translations', $installed_entries);
        }

        // Only cache the translation list when there are no server-side pending
        // items. If the server queued work, leave the existing cache intact so
        // plugins with package_url from a previous run remain visible.
        if (0 === $pending) {
            /**
             * Filter the cache duration (seconds) for the translations result set.
             *
             * @since 1.2.0
             * @param int $seconds Default 1 hour.
             */
            $cache_duration = (int) apply_filters('sd_ai_lang_packs_cache_duration', HOUR_IN_SECONDS);
            // The ledger retains packages returned by prior successful scans.
            // Reusing it prevents a no-op core check from dropping plugin updates.
            set_site_transient('sd_ai_lang_packs_translations_cache', $installed_entries, $cache_duration);
        }

        update_site_option('sd_ai_lang_packs_last_check', current_time('mysql'));
        update_site_option('sd_ai_lang_packs_plugins_checked', $checked);
        update_site_option('sd_ai_lang_packs_core_checked', $core_checked);
        update_site_option('sd_ai_lang_packs_pending_count', $pending);
        update_site_option('sd_ai_lang_packs_plugin_pending_count', $plugin_pending);
        update_site_option('sd_ai_lang_packs_core_pending_count', $core_pending);
        update_site_option('sd_ai_lang_packs_available_count', count($installed_entries));
        set_site_transient('sd_ai_lang_packs_pending_count', $pending, DAY_IN_SECONDS);

        delete_site_option('sd_ai_lang_packs_refresh_state');
    }

    /**
     * Merge newly available packages into the persistent AI translation ledger.
     *
     * A completed scan may contain no new packages because installed AI packs
     * use normal WordPress filenames. Preserve their provenance so the status
     * page can continue to report the value delivered by prior scans.
     *
     * @since 1.0.5
     * @param array $existing Previously installed AI translation entries.
     * @param array $fresh    Entries returned by the completed scan.
     * @return array<int, array<string, mixed>> Merged entries.
     */
    private function merge_translation_entries(array $existing, array $fresh): array {
        $merged = [];

        foreach (array_merge($existing, $fresh) as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            if (
                'core' === (string) ($entry['type'] ?? 'plugin')
                && (string) ($entry['version'] ?? '') !== (string) get_bloginfo('version')
            ) {
                // Core files are replaced in place during a WordPress upgrade.
                // Retaining an old-version ledger row would display and count the
                // current files once for every historical version.
                continue;
            }

            $identity = $this->get_translation_entry_identity($entry);
            if ('' === $identity) {
                continue;
            }

            $merged[$identity] = $entry;
        }

        return array_values($merged);
    }

    /**
     * Build a stable translation-ledger identity without colliding core and
     * plugin entries. Legacy entries keep their existing plugin identity.
     *
     * @since 1.0.5
     * @param array<string, mixed> $entry Translation ledger entry.
     * @return string Stable identity, or an empty string for invalid entries.
     */
    private function get_translation_entry_identity(array $entry): string {
        $type       = (string) ($entry['type'] ?? 'plugin');
        $textdomain = (string) ($entry['textdomain'] ?? $entry['slug'] ?? '');
        $language   = (string) ($entry['language'] ?? '');

        if ('' === $textdomain || '' === $language) {
            return '';
        }

        if ('core' === $type) {
            $version = (string) ($entry['version'] ?? '');
            if (self::CORE_TEXTDOMAIN !== $textdomain || '' === $version) {
                return '';
            }

            return implode('|', ['core', $textdomain, $version, $language]);
        }

        return implode('|', ['plugin', $textdomain, $language]);
    }

    /**
     * Install available AI language packs through WordPress's upgrader API.
     *
     * @since 1.0.0
     * @param array<int, array<string, mixed>> $entries Translation package entries.
     * @return void
     */
    private function install_translation_packages(array $entries): void {
        if (empty($entries)) {
            return;
        }

        if (!class_exists('Language_Pack_Upgrader')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader-skin.php';
            require_once ABSPATH . 'wp-admin/includes/class-automatic-upgrader-skin.php';
            require_once ABSPATH . 'wp-admin/includes/class-language-pack-upgrader.php';
        }

        $upgrader = new \Language_Pack_Upgrader(new \Automatic_Upgrader_Skin());

        $api_host  = (string) wp_parse_url((string) apply_filters('sd_ai_lang_packs_api_base', SD_AI_LANG_PACKS_API_BASE), PHP_URL_HOST);
        $ua_filter = static function ($args, $url) use ($api_host) {
            $host = (string) wp_parse_url((string) $url, PHP_URL_HOST);
            if ('' !== $api_host && 0 === strcasecmp($host, $api_host)) {
                $args['user-agent'] = Translation_API_Client::get_user_agent();
            }
            return $args;
        };
        add_filter('http_request_args', $ua_filter, 99, 2);

        try {
            $this->run_package_upgrades($upgrader, $entries);
        } finally {
            remove_filter('http_request_args', $ua_filter, 99);
        }
    }

    /**
     * Run language-pack upgrades for validated entries.
     *
     * @since 1.0.5
     * @param \Language_Pack_Upgrader $upgrader Upgrader.
     * @param array                   $entries  Translation package entries.
     * @return void
     */
    private function run_package_upgrades($upgrader, array $entries): void {
        foreach ($entries as $entry) {
            if (empty($entry['package']) || empty($entry['slug']) || empty($entry['language'])) {
                continue;
            }

            $type = (string) ($entry['type'] ?? 'plugin');
            if (!in_array($type, ['plugin', 'core'], true)) {
                continue;
            }
            if ('core' === $type && self::CORE_TEXTDOMAIN !== (string) $entry['slug']) {
                continue;
            }

            $package = (string) $entry['package'];
            if (!$this->is_trusted_package_url($package)) {
                continue;
            }

            $downloaded_core_package = null;
            if ('core' === $type) {
                $downloaded_core_package = $this->download_complete_core_package(
                    $package,
                    (string) $entry['language']
                );
                if (is_wp_error($downloaded_core_package)) {
                    continue;
                }
                $package = $downloaded_core_package;
            }

            $language_update = (object) [
                'type'       => $type,
                'slug'       => (string) $entry['slug'],
                'language'   => (string) $entry['language'],
                'version'    => (string) ($entry['version'] ?? ''),
                'updated'    => (string) ($entry['updated'] ?? current_time('mysql')),
                'package'    => $package,
                'autoupdate' => true,
            ];

            $upgrader->bulk_upgrade([$language_update], ['clear_update_cache' => false]);

            if (is_string($downloaded_core_package) && file_exists($downloaded_core_package)) {
                wp_delete_file($downloaded_core_package);
            }
        }
    }

    /**
     * Download and verify a complete replacement core language pack.
     *
     * WordPress clears every core catalog for a locale before extracting one
     * core package, while its native archive check accepts a single catalog.
     * Verify all server-contract domains first so a partial archive cannot erase
     * otherwise valid admin, network-admin, or continents/cities translations.
     *
     * @param string $package_url Trusted package URL.
     * @param string $locale      WordPress locale.
     * @return string|\WP_Error Downloaded package path or validation error.
     */
    private function download_complete_core_package(string $package_url, string $locale) {
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        global $wp_version;
        $supports_php_catalogs = version_compare($wp_version, '6.6', '>=');

        $package_file = download_url($package_url, 300);
        if (is_wp_error($package_file)) {
            return $package_file;
        }

        $archive_files = $this->get_core_archive_files($package_file);
        if (is_wp_error($archive_files)) {
            wp_delete_file($package_file);
            return $archive_files;
        }

        foreach (self::CORE_DOMAIN_FILE_PREFIXES as $file_prefix) {
            $php_catalog = $file_prefix . $locale . '.l10n.php';
            $po_catalog  = $file_prefix . $locale . '.po';
            $mo_catalog  = $file_prefix . $locale . '.mo';
            if (
                (!$supports_php_catalogs || !in_array($php_catalog, $archive_files, true))
                && (
                    !in_array($po_catalog, $archive_files, true)
                    || !in_array($mo_catalog, $archive_files, true)
                )
            ) {
                wp_delete_file($package_file);
                return new \WP_Error(
                    'incomplete_core_language_pack',
                    __('The downloaded AI core language pack is incomplete.', 'superdav-ai-language-packs')
                );
            }
        }

        return $package_file;
    }

    /**
     * List normalized file paths from a downloaded core ZIP archive.
     *
     * @param string $package_file Absolute package path.
     * @return array<int, string>|\WP_Error Archive file names or an error.
     */
    private function get_core_archive_files(string $package_file) {
        $files = [];

        if (class_exists('ZipArchive')) {
            $archive = new \ZipArchive();
            if (true !== $archive->open($package_file)) {
                return new \WP_Error('invalid_core_language_pack', __('The downloaded AI core language pack is not a valid ZIP archive.', 'superdav-ai-language-packs'));
            }
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $name = $archive->getNameIndex($index);
                if (is_string($name)) {
                    $files[] = ltrim(str_replace('\\', '/', $name), '/');
                }
            }
            $archive->close();
        } else {
            if (!class_exists('PclZip')) {
                require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
            }
            $archive = new \PclZip($package_file);
            $entries = $archive->listContent();
            if (!is_array($entries)) {
                return new \WP_Error('invalid_core_language_pack', __('The downloaded AI core language pack is not a valid ZIP archive.', 'superdav-ai-language-packs'));
            }
            foreach ($entries as $entry) {
                if (is_array($entry) && isset($entry['filename'])) {
                    $files[] = ltrim(str_replace('\\', '/', (string) $entry['filename']), '/');
                }
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Check whether a language-pack URL belongs to the configured API host.
     *
     * @since 1.0.0
     * @param string $package_url Package URL returned by the translation API.
     * @return bool True when the package URL host matches the API host.
     */
    private function is_trusted_package_url(string $package_url): bool {
        $api_base       = (string) apply_filters('sd_ai_lang_packs_api_base', SD_AI_LANG_PACKS_API_BASE);
        $package_scheme = wp_parse_url($package_url, PHP_URL_SCHEME);
        $package_host   = wp_parse_url($package_url, PHP_URL_HOST);
        $api_scheme     = wp_parse_url($api_base, PHP_URL_SCHEME);
        $api_host       = wp_parse_url($api_base, PHP_URL_HOST);

        return is_string($package_scheme)
            && is_string($package_host)
            && is_string($api_scheme)
            && is_string($api_host)
            && strtolower($package_scheme) === strtolower($api_scheme)
            && strtolower($package_host) === strtolower($api_host);
    }

    /**
     * Filter translations API results.
     *
     * @since 1.0.0
     * @param array|bool $result The API result.
     * @param string     $type   The type of translations being requested ('plugins' or 'core').
     * @param object|array $args Arguments used to query for translations.
     * @return array|bool Modified result.
     */
    public function filter_translations_api($result, string $type, $args) {
        if (!in_array($type, ['plugins', 'core'], true)) {
            return $result;
        }

        // This pre-request filter must preserve false so WordPress still calls
        // its official API. AI results are merged by filter_translations_api_result().
        if (false === get_site_transient('sd_ai_lang_packs_translations_cache')) {
            if (!wp_next_scheduled('sd_ai_lang_packs_refresh_cache')) {
                wp_schedule_single_event(time() + 5, 'sd_ai_lang_packs_refresh_cache');
            }
        }

        return $result;
    }

    /**
     * Merge cached AI packages into the completed official API response.
     *
     * @since 1.0.5
     * @param array|\WP_Error $result Completed translation API response.
     * @param string          $type   Requested translation type.
     * @param object|array    $args   Translation API arguments.
     * @return array|\WP_Error Modified response.
     */
    public function filter_translations_api_result($result, string $type, $args) {
        if (!in_array($type, ['plugins', 'core'], true)) {
            return $result;
        }

        $api_error = is_wp_error($result) ? $result : null;
        if ($api_error) {
            // A cached package remains a safe fallback when WordPress.org is
            // temporarily unavailable. Preserve the error if nothing matches.
            $result = ['translations' => []];
        }

        $cached = get_site_transient('sd_ai_lang_packs_translations_cache');
        if (!is_array($cached) || empty($cached)) {
            return $api_error ?? $result;
        }

        $slugs = is_object($args)
            ? ($args->slugs ?? null)
            : ($args['slugs'] ?? null);
        $wanted_slugs   = !empty($slugs) ? (array) $slugs : null;
        $wanted_version = $this->get_translation_api_argument($args, 'version');

        if ('core' === $type && '' === $wanted_version) {
            // A core package without an exact version could cross an upgrade.
            return $api_error ?? $result;
        }

        $added_cached_package = false;
        foreach ($cached as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $entry_type = (string) ($entry['type'] ?? 'plugin');
            if ('plugins' === $type) {
                if ('plugin' !== $entry_type) {
                    continue;
                }
                if ($wanted_slugs !== null && !in_array($entry['slug'] ?? '', $wanted_slugs, true)) {
                    continue;
                }
            } elseif (
                'core' !== $entry_type
                || self::CORE_TEXTDOMAIN !== (string) ($entry['slug'] ?? '')
                || $wanted_version !== (string) ($entry['version'] ?? '')
            ) {
                continue;
            }

            if (!isset($result['translations']) || !is_array($result['translations'])) {
                $result['translations'] = [];
            }

            $matching_official_entries = array_filter(
                $result['translations'],
                static function ($official_entry) use ($entry): bool {
                    return is_array($official_entry)
                        && (string) ($official_entry['language'] ?? '') === (string) ($entry['language'] ?? '')
                        && (string) ($official_entry['version'] ?? '') === (string) ($entry['version'] ?? '');
                }
            );

            // Let a newer official package supersede the cached merged package.
            // A subsequent AI refresh can replace it again after incorporating
            // those human translations.
            $entry_updated = strtotime((string) ($entry['updated'] ?? ''));
            foreach ($matching_official_entries as $official_entry) {
                $official_updated = strtotime((string) ($official_entry['updated'] ?? ''));
                if (!$entry_updated || !$official_updated || $official_updated > $entry_updated) {
                    continue 2;
                }
            }

            // The AI package is a merged superset of the official package for
            // this exact target. Replace that one offer rather than returning
            // duplicate updates whose installation order would be ambiguous.
            $result['translations'] = array_values(array_filter(
                $result['translations'],
                static function ($official_entry) use ($entry): bool {
                    return !is_array($official_entry)
                        || (string) ($official_entry['language'] ?? '') !== (string) ($entry['language'] ?? '')
                        || (string) ($official_entry['version'] ?? '') !== (string) ($entry['version'] ?? '');
                }
            ));
            $result['translations'][] = $entry;
            $added_cached_package     = true;
        }

        return $api_error && !$added_cached_package ? $api_error : $result;
    }

    /**
     * Read one translations API argument from WordPress's object or array shape.
     *
     * @since 1.0.5
     * @param mixed  $args API arguments.
     * @param string $key  Argument name.
     * @return string Argument value, or an empty string when omitted.
     */
    private function get_translation_api_argument($args, string $key): string {
        if (is_object($args) && isset($args->{$key})) {
            return (string) $args->{$key};
        }
        if (is_array($args) && isset($args[$key])) {
            return (string) $args[$key];
        }

        return '';
    }

    /**
     * Get the plugin textdomain from plugin data.
     *
     * @since 1.0.0
     * @param string $plugin_file Plugin file path.
     * @param array  $plugin_data Plugin data.
     * @return string Textdomain.
     */
    private function get_plugin_textdomain(string $plugin_file, array $plugin_data): string {
        // Check if TextDomain is explicitly defined.
        if (!empty($plugin_data['TextDomain'])) {
            return $plugin_data['TextDomain'];
        }

        // Fallback to plugin slug.
        $slug = dirname($plugin_file);
        if ('.' === $slug || empty($slug)) {
            $slug = basename($plugin_file, '.php');
        }

        return sanitize_title($slug);
    }

    /**
     * Get needed translations for a plugin.
     *
     * Checks which translations are needed based on:
     * 1. Site language
     * 2. Installed translations and their completeness
     * 3. Whether to fill incomplete translations
     *
     * @since 1.0.0
     * @param string $textdomain Plugin textdomain (keys installed-translations map).
     * @param string $slug       Plugin slug / folder name (keys available-translations map).
     * @param array  $installed  Optional pre-fetched wp_get_installed_translations('plugins').
     * @param array  $available    Optional pre-built [slug => [locale => true]] map.
     * @param array  $site_locales Optional pre-fetched locales needed by the site/network/users.
     * @return array Array of locale codes that need AI translations.
     */
    private function get_needed_translations(
        string $textdomain,
        string $slug = '',
        array $installed = [],
        array $available = [],
        array $site_locales = []
    ): array {
        $needed_locales = !empty($site_locales) ? $site_locales : $this->get_site_locales();

        // Filter out English/site-default markers (no translation needed).
        $needed_locales = array_diff($needed_locales, ['en_US', 'en', 'site-default']);

        // Use prefetched maps when supplied (chunked refresh path); otherwise
        // fetch them lazily for ad-hoc callers.
        $installed_translations = !empty($installed) ? $installed : wp_get_installed_translations('plugins');
        if (empty($available)) {
            $available = $this->get_available_translations_map();
        }
        $needed = [];
        /**
         * Filter whether to fill gaps in incomplete official translations.
         *
         * @since 1.0.0
         * @param bool $fill_incomplete Default true.
         */
        $fill_incomplete = (bool) apply_filters('sd_ai_lang_packs_fill_incomplete', true);

        foreach ($needed_locales as $locale) {
            // Check if we have official translations from wordpress.org.
            // Pass both textdomain (for installed map) and slug (for available
            // translations, which are keyed by plugin slug).
            $has_official = $this->has_official_translation($textdomain, $slug, $locale, $installed_translations, $available);

            if (!$has_official) {
                // No official translation, AI translation needed.
                $needed[] = $locale;
            } elseif ($fill_incomplete) {
                // Check if official translation is 100% complete.
                $completeness = $this->get_translation_completeness($textdomain, $locale, $installed_translations);

                if ($completeness < 100) {
                    $needed[] = $locale;
                }
            }
        }

        return array_unique($needed);
    }

    /**
     * Check if a plugin has an official translation, using WordPress APIs.
     *
     * Two sources:
     *
     * 1. wp_get_installed_translations('plugins') — translations already
     *    on disk, keyed by textdomain. If installed, it's official.
     * 2. wp_get_translation_updates() — populated by WordPress's normal
     *    update-check cycle and keyed by plugin slug.
     *
     * Anything not in either cache is treated as missing → AI fills the
     * gap. WordPress will overwrite our AI .mo if/when wp.org publishes
     * an official one (core's Language_Pack_Upgrader runs after ours).
     *
     * @since 1.2.0
     * @param string $textdomain Plugin textdomain (keys the installed-translations map).
     * @param string $slug       Plugin slug / folder name. Pass '' when unknown.
     * @param string $locale     Locale code.
     * @param array  $installed  Pre-fetched wp_get_installed_translations('plugins').
     * @param array  $available  Pre-built [slug => [locale => true]] map.
     * @return bool True if WordPress already knows of an official translation.
     */
    private function has_official_translation(
        string $textdomain,
        string $slug,
        string $locale,
        array $installed = [],
        array $available = []
    ): bool {
        // Installed translations on disk are indexed by textdomain.
        if (isset($installed[$textdomain][$locale])) {
            return true;
        }

        // Available translations from wp.org are indexed by plugin slug,
        // which may differ from textdomain.
        $lookup_keys = array_filter(array_unique([$slug, $textdomain]));
        foreach ($lookup_keys as $key) {
            if (isset($available[$key][$locale])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build a [slug => [locale => true]] map from WordPress translation data.
     *
     * @since 1.2.0
     * @return array<string, array<string, bool>>
     */
    private function get_available_translations_map(): array {
        $map = [];

        if (!function_exists('wp_get_translation_updates')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }

        $translation_updates = wp_get_translation_updates();
        if (empty($translation_updates)) {
            return $map;
        }

        foreach ($translation_updates as $entry) {
            if ('plugin' !== ($entry->type ?? '')) {
                continue;
            }
            if (empty($entry->slug) || empty($entry->language)) {
                continue;
            }
            $map[(string) $entry->slug][(string) $entry->language] = true;
        }

        return $map;
    }

    /**
     * Get all locales needed by the site, network, and user profiles.
     *
     * @since 1.0.0
     * @return array<int, string> Locale codes.
     */
    private function get_site_locales(): array {
        static $cached_locales = null;

        if (null !== $cached_locales) {
            return $cached_locales;
        }

        $locales = array_map('strval', $this->locale_discovery->get_locales());

        $cached_locales = empty($locales) ? ['en_US'] : $locales;

        return $cached_locales;
    }

    /**
     * Get deterministic non-English locales for the versioned core target.
     *
     * The server evaluates all core domains together, so this method only
     * identifies requested locales. It deliberately does not infer complete
     * core coverage from the installed default, admin, or network-admin file.
     *
     * @since 1.0.5
     * @return array<int, string> Locale codes.
     */
    private function get_core_translation_locales(): array {
        $locales = [];

        foreach ($this->get_site_locales() as $locale) {
            if (
                !$this->locale_discovery->is_translation_locale($locale)
                || !$this->is_valid_core_locale($locale)
                || $this->is_core_locale_complete($locale)
            ) {
                continue;
            }
            $locales[] = $locale;
        }

        $locales = array_values(array_unique($locales));
        sort($locales);

        return $locales;
    }

    /**
     * Check whether every native WordPress core domain proves a locale complete.
     *
     * A single default-domain PO file is not enough: WordPress core also ships
     * administration, network administration, and continents/cities domains.
     * Missing or unreadable PO metadata is treated as potentially incomplete so
     * the server can safely evaluate it instead of suppressing a needed gap-fill.
     *
     * @since 1.0.5
     * @param string $locale Locale code.
     * @return bool True only when all expected core domains are complete.
     */
    private function is_core_locale_complete(string $locale): bool {
        if (!$this->is_valid_core_locale($locale)) {
            return false;
        }

        foreach (self::CORE_DOMAIN_FILE_PREFIXES as $file_prefix) {
            $po_file = WP_LANG_DIR . '/' . $file_prefix . $locale . '.po';
            if (!$this->is_translation_file_complete($po_file)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate a WordPress locale before using it in a core package filename.
     *
     * Supports standard variants such as de_DE_formal while excluding path
     * separators and malformed numeric option values.
     *
     * @param string $locale Locale code.
     * @return bool Whether the locale is safe and structurally plausible.
     */
    private function is_valid_core_locale(string $locale): bool {
        return 1 === preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $locale);
    }

    /**
     * Check one PO catalog for complete, non-fuzzy singular and plural entries.
     *
     * @since 1.0.5
     * @param string $po_file Absolute PO file path.
     * @return bool Whether the catalog proves complete coverage.
     */
    private function is_translation_file_complete(string $po_file): bool {
        if (!is_readable($po_file)) {
            return false;
        }

        if (!class_exists('PO')) {
            require_once ABSPATH . WPINC . '/pomo/po.php';
        }

        $po = new \PO();
        if (!$po->import_from_file($po_file) || empty($po->entries)) {
            return false;
        }

        $plural_forms = (string) ($po->headers['Plural-Forms'] ?? '');
        $plural_count = 1;
        if (preg_match('/nplurals\s*=\s*(\d+)/i', $plural_forms, $matches)) {
            $plural_count = max(1, (int) $matches[1]);
        }

        foreach ($po->entries as $entry) {
            if (!empty($entry->flags) && in_array('fuzzy', $entry->flags, true)) {
                return false;
            }

            $translations  = is_array($entry->translations ?? null) ? $entry->translations : [];
            $required_forms = !empty($entry->plural) ? $plural_count : 1;
            if (count($translations) < $required_forms) {
                return false;
            }

            for ($index = 0; $index < $required_forms; $index++) {
                if (!isset($translations[$index]) || '' === trim((string) $translations[$index])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Infer whether a plugin uses WordPress.org or another update source.
     *
     * @since 1.0.0
     * @param array $plugin_data Plugin header data from get_plugins().
     * @return string Source label for the translation API.
     */
    private function get_plugin_source(array $plugin_data): string {
        $update_uri = (string) ($plugin_data['UpdateURI'] ?? '');

        return '' === $update_uri ? 'wporg' : 'premium';
    }

    /**
     * Get translation completeness percentage.
     *
     * When a .po file is installed locally, parses it to count how many
     * strings have non-empty translations. WordPress's installed-translations
     * metadata does NOT include a completeness field, so without reading
     * the actual .po file the code would always assume 100% — silently
     * skipping plugins with partial official translations.
     *
     * @since 1.0.0
     * @param string $textdomain           Plugin textdomain.
     * @param string $locale               Locale code.
     * @param array  $installed_translations Installed translations data.
     * @return int Completeness percentage (0-100).
     */
    private function get_translation_completeness(string $textdomain, string $locale, array $installed_translations): int {
        if (!isset($installed_translations[$textdomain][$locale])) {
            return 0;
        }

        // Try to determine actual completeness by parsing the .po file.
        $po_file = WP_LANG_DIR . '/plugins/' . $textdomain . '-' . $locale . '.po';

        if (file_exists($po_file)) {
            return $this->count_po_completeness($po_file);
        }

        // .mo exists but .po is missing (can happen after manual cleanup).
        // Can't verify completeness — assume incomplete so fill_incomplete
        // can send it to the server for gap-filling.
        return 99;
    }

    /**
     * Count translation completeness by parsing a .po file.
     *
     * Reads the .po file and counts msgid/msgstr pairs. A msgid with a
     * non-empty msgstr (or at least one non-empty msgstr[] for plurals)
     * is counted as translated. The PO header entry (empty msgid) is
     * excluded from the count.
     *
     * @since 1.2.0
     * @param string $po_file Absolute path to the .po file.
     * @return int Completeness percentage (0-100).
     */
    private function count_po_completeness(string $po_file): int {
        // Use WP's PO parser for reliable multi-line & plural handling.
        if (!class_exists('PO')) {
            require_once ABSPATH . WPINC . '/pomo/po.php';
        }

        $po = new \PO();
        if (!$po->import_from_file($po_file)) {
            return 0;
        }

        $total      = 0;
        $translated = 0;

        foreach ($po->entries as $entry) {
            // Skip fuzzy entries in the count — they aren't served to users.
            if (!empty($entry->flags) && in_array('fuzzy', $entry->flags, true)) {
                $total++;
                continue;
            }

            $total++;

            // Check if at least the first translation form is non-empty.
            if (!empty($entry->translations[0])) {
                $translated++;
            }
        }

        if ($total === 0) {
            return 100; // Empty PO = nothing to translate.
        }

        return (int) round(($translated / $total) * 100);
    }

    /**
     * Allow WordPress to download from the translation server's host.
     *
     * WordPress's SSRF protection blocks HTTP requests to private/reserved
     * IPs. In development environments where the translation server resolves
     * to a LAN address, this filter marks the server's hostname as external
     * so download_url() and wp_safe_remote_get() succeed.
     *
     * In production this is a no-op since the server resolves to a public IP.
     *
     * @since 1.2.0
     * @param bool   $is_external Whether the host is external.
     * @param string $host        The hostname being checked.
     * @return bool True if the host matches the translation server.
     */
    public function allow_translation_server_host( bool $is_external, string $host ): bool {
        if ( $is_external ) {
            return true;
        }

        $server_host = wp_parse_url( SD_AI_LANG_PACKS_API_BASE, PHP_URL_HOST );
        if ( $host === $server_host ) {
            return true;
        }

        return false;
    }

    /**
     * Schedule async translation request after profile change.
     *
     * Defers the slow API/network work to wp-cron so the profile save
     * request stays fast. Cron fires within seconds on the next page load.
     *
     * @since 1.0.0
     * @param int $user_id User ID.
     * @return void
     */
    public function schedule_translation_request_for_user(int $user_id): void {
        $locale = get_user_meta($user_id, 'locale', true);
        if (!is_string($locale)) {
            return;
        }
        $locale = trim($locale);
        if (!$this->locale_discovery->is_translation_locale($locale)) {
            return;
        }
        if (!wp_next_scheduled('sd_ai_lang_packs_request_user_locale', [$user_id])) {
            wp_schedule_single_event(time() + 5, 'sd_ai_lang_packs_request_user_locale', [$user_id]);
        }
    }

    /**
     * Request AI translations after a user profile change.
     *
     * Fires when a user updates their profile (including the language
     * preference). Detects new locales and immediately asks the API
     * to generate translations for installed plugins and WordPress core.
     *
     * @since 1.0.0
     * @param int $user_id User ID.
     * @return void
     */
    public function maybe_request_translations_for_user(int $user_id): void {
        $locale = get_user_meta($user_id, 'locale', true);
        if (!is_string($locale)) {
            return;
        }
        $locale = trim($locale);
        if (!$this->locale_discovery->is_translation_locale($locale)) {
            return;
        }

        // De-dupe: only fire once per locale per day.
        $marker = 'sd_ai_lang_packs_user_locale_' . md5($locale);
        if (get_site_transient($marker)) {
            return;
        }
        set_site_transient($marker, 1, DAY_IN_SECONDS);

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = wp_get_installed_translations('plugins');
        $available = $this->get_available_translations_map();

        // Build one batch request for every plugin missing this locale.
        $batch = [];
        foreach (get_plugins() as $plugin_file => $plugin_data) {
            $textdomain = $this->get_plugin_textdomain((string) $plugin_file, $plugin_data);
            $slug       = dirname((string) $plugin_file);
            if ('.' === $slug || '' === $slug) {
                $slug = sanitize_title(basename((string) $plugin_file, '.php'));
            }
            if ($this->has_official_translation($textdomain, $slug, $locale, $installed, $available)) {
                continue;
            }
            $batch[] = [
                'textdomain' => $textdomain,
                'version'    => $plugin_data['Version'] ?? '1.0.0',
            ];
        }

        // Single typed batch — the server determines core completeness across
        // all native domains before generating any AI gap-fill package.
        $core_version = (string) get_bloginfo('version');
        $core_target  = '' === $core_version || $this->is_core_locale_complete($locale)
            ? null
            : ['version' => $core_version];

        if (empty($batch) && null === $core_target) {
            return;
        }

        $this->api_client->batch_check_translations($batch, [$locale], $core_target);
    }

    /**
     * Cleanup old AI translation files.
     *
     * @since 1.0.0
     * @return void
     */
    public function cleanup_old_translations(): void {
        $languages_dir = WP_LANG_DIR . '/plugins';

        if (!is_dir($languages_dir)) {
            return;
        }

        // Clean up only legacy AI translation files that used the old
        // non-standard -gratis-ai suffix. Current language packs use normal
        // WordPress filenames ({textdomain}-{locale}.mo), so deleting by age
        // would risk removing active or official translations.
        $files = glob($languages_dir . '/*-gratis-ai.mo');

        foreach ($files as $file) {
            $file_time = filemtime($file);

            // Delete files older than 30 days.
            if ($file_time && (time() - $file_time) > (30 * DAY_IN_SECONDS)) {
                wp_delete_file($file);

                // Also delete the .po file if it exists.
                $po_file = str_replace('.mo', '.po', $file);
                if (file_exists($po_file)) {
                    wp_delete_file($po_file);
                }
            }
        }
    }

}
