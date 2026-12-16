<?php declare(strict_types=1);

/**
 * Plugin Name:       Taxmod Nexar
 * Description:       Nexar (Octopart) for the Taxonomy Modeller: offers of many authorized distributors over the Nexar supply API for the purchasing page.
 * Version:           0.0.4
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Stefan Fambach (SteFam), Claude (Anthropic AI)
 * Author URI:        https://www.fambach.net
 * License:           PolyForm Noncommercial 1.0.0
 * License URI:       https://polyformproject.org/licenses/noncommercial/1.0.0/
 * Text Domain:       taxapinexar
 * GitHub Plugin URI: sfambach/wp_tax_api_nexar
 * Primary Branch:    main
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md
 */

if (! defined('ABSPATH')) {
    exit;
}

$taxapinexarAutoloader = __DIR__ . '/vendor/autoload.php';

if (! is_readable($taxapinexarAutoloader)) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p><strong>Taxmod Nexar:</strong> '
            . esc_html__('run "composer install" in the plugin folder — the autoloader is missing.', 'taxapinexar')
            . '</p></div>';
    });

    return;
}

require_once $taxapinexarAutoloader;

TaxApiNexar\WordPress\Plugin::boot();
