<?php
if (! defined('ABSPATH')) exit;

/**
 * Google Maps Settings
 * ---------------------
 * The pickup/destination address fields use the Google Places Autocomplete
 * API so that typing a few letters of an area name surfaces every
 * street-level result in that area, plus named places like airport
 * terminals (Heathrow T1-T5, etc.) — something the previous Nominatim
 * (OpenStreetMap) search could not reliably do. This requires a Google
 * Maps API key with the "Places API" and "Maps JavaScript API" enabled
 * and billing set up on the Google Cloud project.
 */

function oracle_booking_maps_menu()
{
    add_submenu_page(
        'oracle-bookings',
        'Google Maps Settings',
        'Maps Settings',
        'manage_options',
        'oracle-bookings-maps',
        'oracle_booking_maps_page'
    );
}
add_action('admin_menu', 'oracle_booking_maps_menu');

function oracle_booking_get_google_maps_key()
{
    return trim((string) get_option('oracle_booking_google_maps_key', ''));
}

function oracle_booking_maps_page()
{
    if (! current_user_can('manage_options')) return;

    $notice = '';

    if (isset($_POST['oracle_booking_maps_save']) && check_admin_referer('oracle_booking_maps_save_action')) {
        update_option('oracle_booking_google_maps_key', sanitize_text_field($_POST['google_maps_key'] ?? ''));
        $notice = '<div class="notice notice-success is-dismissible"><p>Google Maps settings saved.</p></div>';
    }

    $key = oracle_booking_get_google_maps_key();
    ?>
    <div class="wrap">
        <h1>Google Maps Settings</h1>
        <p>The booking form's pickup / destination fields use <strong>Google Places Autocomplete</strong> to suggest
            exact addresses, streets and named places (e.g. individual airport terminals) as the customer types.
            Paste a Google Maps API key below to enable it.</p>
        <?php echo $notice; ?>

        <form method="post" style="max-width:640px;background:#fff;border:1px solid #ccd0d4;border-radius:6px;padding:24px;margin-bottom:24px;">
            <?php wp_nonce_field('oracle_booking_maps_save_action'); ?>
            <table class="form-table">
                <tr>
                    <th scope="row"><label for="ob-gmaps-key">Google Maps API Key</label></th>
                    <td>
                        <input id="ob-gmaps-key" type="text" name="google_maps_key" value="<?php echo esc_attr($key); ?>" class="regular-text" placeholder="AIza...">
                        <p class="description">
                            Create a key in the
                            <a href="https://console.cloud.google.com/google/maps-apis/credentials" target="_blank" rel="noopener">Google Cloud Console</a>
                            and enable <strong>"Places API"</strong> and <strong>"Maps JavaScript API"</strong> on that project (billing must be
                            enabled on the project — Google gives a monthly free credit that covers most small/medium sites).
                            Restrict the key to your site's domain(s) under "Application restrictions" for security.
                        </p>
                    </td>
                </tr>
            </table>
            <button type="submit" name="oracle_booking_maps_save" value="1" class="button button-primary">Save Maps Settings</button>
        </form>

        <?php if (! $key): ?>
            <div class="notice notice-warning inline" style="max-width:640px;"><p>No API key set yet — the pickup / destination fields will fall back to basic address search until one is added here.</p></div>
        <?php endif; ?>
    </div>
    <?php
}
