<?php

namespace Carbon\Pay;

/**
 * Runs once after the plugin is updated: removes what earlier Carbon versions saved and this one no
 * longer uses. Never touches orders.
 */
final class Upgrade
{
    public const VERSION_OPTION = 'carbon_pay_version';

    /** Background job of 1.0.0 that changed older orders. */
    public const OBSOLETE_JOB = 'carbon_pay_migrate_orders';

    public function register(): void
    {
        add_action('init', [$this, 'maybeRun']);
    }

    public function maybeRun(): void
    {
        if (get_option(self::VERSION_OPTION) === CARBON_PAY_VERSION) {
            return;
        }

        $this->removeObsoleteSettings();
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::OBSOLETE_JOB);
        }

        update_option(self::VERSION_OPTION, CARBON_PAY_VERSION);
    }

    /**
     * @return bool True when the saved settings changed.
     */
    public function removeObsoleteSettings(): bool
    {
        $settings = get_option(Settings::OPTION);
        if (!is_array($settings)) {
            return false;
        }

        $cleaned = array_diff_key($settings, array_flip(Settings::OBSOLETE_KEYS));
        if ($cleaned === $settings) {
            return false;
        }

        update_option(Settings::OPTION, $cleaned);

        return true;
    }
}
