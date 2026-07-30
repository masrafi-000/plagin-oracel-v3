<?php
if (! defined('ABSPATH')) exit;

/**
 * Bookings -> Pricing Settings
 * Lets the site owner fully manage vehicle types (name, description,
 * per-mile rate) and airport drop-off add-ons (name, flat price) from
 * wp-admin, with no code changes needed. New vehicles/add-ons created
 * here show up on the front-end booking form immediately.
 */
function oracle_booking_pricing_menu()
{
    add_submenu_page(
        'oracle-bookings',
        'Pricing Settings',
        'Pricing Settings',
        'manage_options',
        'oracle-booking-pricing',
        'oracle_booking_pricing_page'
    );
}
add_action('admin_menu', 'oracle_booking_pricing_menu');

/**
 * Turn "Executive Saloon" into a safe, unique option id like
 * "executive-saloon" (or "executive-saloon-2" if that's taken).
 */
function oracle_booking_unique_id($name, $existing)
{
    $base = sanitize_title($name);
    if ($base === '') $base = 'item';
    $id  = $base;
    $ids = wp_list_pluck($existing, 'id');
    $n   = 2;
    while (in_array($id, $ids, true)) {
        $id = $base . '-' . $n;
        $n++;
    }
    return $id;
}

function oracle_booking_pricing_page()
{
    if (! current_user_can('manage_options')) return;

    $vehicles = oracle_booking_vehicle_options();
    $addons   = oracle_booking_airport_addons();
    $notice   = '';
    $notice_type = 'success';

    // --- Delete actions arrive as a nonce-protected GET link ---
    if (isset($_GET['pricing_action']) && isset($_GET['id'])) {
        $get_action = sanitize_text_field($_GET['pricing_action']);
        $get_id     = sanitize_text_field($_GET['id']);

        if ($get_action === 'delete_vehicle' && wp_verify_nonce($_GET['_wpnonce'] ?? '', 'oracle_booking_delete_vehicle_' . $get_id)) {
            if (count($vehicles) <= 1) {
                $notice = 'You must keep at least one vehicle type — add a replacement before deleting this one.';
                $notice_type = 'error';
            } else {
                $vehicles = array_values(array_filter($vehicles, function ($v) use ($get_id) {
                    return $v['id'] !== $get_id;
                }));
                update_option('oracle_booking_vehicles', $vehicles);
                $notice = 'Vehicle deleted.';
            }
        } elseif ($get_action === 'delete_addon' && wp_verify_nonce($_GET['_wpnonce'] ?? '', 'oracle_booking_delete_addon_' . $get_id)) {
            $addons = array_values(array_filter($addons, function ($a) use ($get_id) {
                return $a['id'] !== $get_id;
            }));
            update_option('oracle_booking_addons', $addons);
            $notice = 'Add-on deleted.';
        }
    }

    // --- Add / update actions arrive as a nonce-protected POST form ---
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pricing_action']) && check_admin_referer('oracle_booking_pricing_action')) {
        $action = sanitize_text_field($_POST['pricing_action']);

        switch ($action) {

            case 'add_vehicle':
                $name = sanitize_text_field($_POST['name'] ?? '');
                $desc = sanitize_text_field($_POST['desc'] ?? '');
                $rate = (float) ($_POST['rate'] ?? 0);
                if ($name === '' || $rate <= 0) {
                    $notice = 'Please enter a vehicle name and a rate greater than £0.';
                    $notice_type = 'error';
                    break;
                }
                $vehicles[] = [
                    'id'   => oracle_booking_unique_id($name, $vehicles),
                    'name' => $name,
                    'desc' => $desc,
                    'rate' => round($rate, 2),
                ];
                update_option('oracle_booking_vehicles', $vehicles);
                $notice = 'Vehicle "' . esc_html($name) . '" added.';
                break;

            case 'update_vehicle':
                $id   = sanitize_text_field($_POST['id'] ?? '');
                $name = sanitize_text_field($_POST['name'] ?? '');
                $desc = sanitize_text_field($_POST['desc'] ?? '');
                $rate = (float) ($_POST['rate'] ?? 0);
                if ($name === '' || $rate <= 0) {
                    $notice = 'Please enter a vehicle name and a rate greater than £0.';
                    $notice_type = 'error';
                    break;
                }
                foreach ($vehicles as &$v) {
                    if ($v['id'] === $id) {
                        $v['name'] = $name;
                        $v['desc'] = $desc;
                        $v['rate'] = round($rate, 2);
                        break;
                    }
                }
                unset($v);
                update_option('oracle_booking_vehicles', $vehicles);
                $notice = 'Vehicle updated.';
                break;

            case 'add_addon':
                $name  = sanitize_text_field($_POST['name'] ?? '');
                $price = (float) ($_POST['price'] ?? 0);
                if ($name === '' || $price < 0) {
                    $notice = 'Please enter an add-on name and a valid price.';
                    $notice_type = 'error';
                    break;
                }
                $addons[] = [
                    'id'    => oracle_booking_unique_id($name, $addons),
                    'name'  => $name,
                    'price' => round($price, 2),
                ];
                update_option('oracle_booking_addons', $addons);
                $notice = 'Add-on "' . esc_html($name) . '" added.';
                break;

            case 'update_addon':
                $id    = sanitize_text_field($_POST['id'] ?? '');
                $name  = sanitize_text_field($_POST['name'] ?? '');
                $price = (float) ($_POST['price'] ?? 0);
                if ($name === '' || $price < 0) {
                    $notice = 'Please enter an add-on name and a valid price.';
                    $notice_type = 'error';
                    break;
                }
                foreach ($addons as &$a) {
                    if ($a['id'] === $id) {
                        $a['name']  = $name;
                        $a['price'] = round($price, 2);
                        break;
                    }
                }
                unset($a);
                update_option('oracle_booking_addons', $addons);
                $notice = 'Add-on updated.';
                break;
        }
    }

    // Re-fetch after any change so the tables below reflect the latest state.
    $vehicles = oracle_booking_vehicle_options();
    $addons   = oracle_booking_airport_addons();
    ?>
    <div class="wrap oracle-booking-admin">
        <h1 class="wp-heading-inline">Pricing Settings</h1>
        <p style="max-width:720px;color:#555;">Manage the vehicle types and per-mile rates, and the airport
            drop-off add-ons, shown on your booking form. Changes here appear on the live form immediately —
            no code or file editing needed.</p>

        <?php if ($notice): ?>
            <div class="notice notice-<?php echo $notice_type === 'error' ? 'error' : 'success'; ?> is-dismissible">
                <p><?php echo esc_html($notice); ?></p>
            </div>
        <?php endif; ?>

        <h2 style="margin-top:30px;">Vehicle Types &amp; Per-Mile Rates</h2>
        <table class="wp-list-table widefat fixed striped" style="max-width:900px;">
            <thead>
                <tr>
                    <th>Vehicle</th>
                    <th style="width:160px;"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($vehicles as $v):
                    $delete_url = wp_nonce_url(
                        admin_url('admin.php?page=oracle-booking-pricing&pricing_action=delete_vehicle&id=' . urlencode($v['id'])),
                        'oracle_booking_delete_vehicle_' . $v['id']
                    );
                ?>
                    <tr>
                        <td>
                            <form method="post" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;">
                                <?php wp_nonce_field('oracle_booking_pricing_action'); ?>
                                <input type="hidden" name="pricing_action" value="update_vehicle">
                                <input type="hidden" name="id" value="<?php echo esc_attr($v['id']); ?>">
                                <label style="font-size:12px;color:#666;">Name
                                    <input type="text" name="name" value="<?php echo esc_attr($v['name']); ?>" class="regular-text" required>
                                </label>
                                <label style="font-size:12px;color:#666;">Description
                                    <input type="text" name="desc" value="<?php echo esc_attr($v['desc']); ?>" class="regular-text">
                                </label>
                                <label style="font-size:12px;color:#666;">Rate £/mile
                                    <input type="number" step="0.01" min="0.01" name="rate" value="<?php echo esc_attr($v['rate']); ?>" style="width:90px;" required>
                                </label>
                                <button type="submit" class="button button-primary button-small">Save</button>
                            </form>
                        </td>
                        <td>
                            <a href="<?php echo esc_url($delete_url); ?>" class="button button-small" style="color:#e03131;border-color:#e03131;" onclick="return confirm('Delete this vehicle type?');">Delete</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <h3 style="margin-top:24px;">Add a New Vehicle Type</h3>
        <form method="post" style="max-width:900px;background:#fff;border:1px solid #ccd0d4;border-radius:6px;padding:18px;">
            <?php wp_nonce_field('oracle_booking_pricing_action'); ?>
            <input type="hidden" name="pricing_action" value="add_vehicle">
            <table class="form-table" style="margin:0;">
                <tr>
                    <th style="width:140px;"><label>Name</label></th>
                    <td><input type="text" name="name" class="regular-text" placeholder="e.g. Luxury MPV" required></td>
                </tr>
                <tr>
                    <th><label>Description</label></th>
                    <td><input type="text" name="desc" class="regular-text" style="width:100%;max-width:420px;" placeholder="e.g. Up to 6 pax · 6 bags"></td>
                </tr>
                <tr>
                    <th><label>Rate (£ / mile)</label></th>
                    <td><input type="number" step="0.01" min="0.01" name="rate" placeholder="e.g. 3.00" required></td>
                </tr>
            </table>
            <p><button type="submit" class="button button-primary">Add Vehicle</button></p>
        </form>

        <h2 style="margin-top:40px;">Airport Drop-off Add-ons</h2>
        <table class="wp-list-table widefat fixed striped" style="max-width:700px;">
            <thead>
                <tr>
                    <th>Add-on</th>
                    <th style="width:160px;"></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($addons): foreach ($addons as $a):
                    $delete_url = wp_nonce_url(
                        admin_url('admin.php?page=oracle-booking-pricing&pricing_action=delete_addon&id=' . urlencode($a['id'])),
                        'oracle_booking_delete_addon_' . $a['id']
                    );
                ?>
                    <tr>
                        <td>
                            <form method="post" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;">
                                <?php wp_nonce_field('oracle_booking_pricing_action'); ?>
                                <input type="hidden" name="pricing_action" value="update_addon">
                                <input type="hidden" name="id" value="<?php echo esc_attr($a['id']); ?>">
                                <label style="font-size:12px;color:#666;">Name
                                    <input type="text" name="name" value="<?php echo esc_attr($a['name']); ?>" class="regular-text" required>
                                </label>
                                <label style="font-size:12px;color:#666;">Price £
                                    <input type="number" step="0.01" min="0" name="price" value="<?php echo esc_attr($a['price']); ?>" style="width:90px;" required>
                                </label>
                                <button type="submit" class="button button-primary button-small">Save</button>
                            </form>
                        </td>
                        <td>
                            <a href="<?php echo esc_url($delete_url); ?>" class="button button-small" style="color:#e03131;border-color:#e03131;" onclick="return confirm('Delete this add-on?');">Delete</a>
                        </td>
                    </tr>
                <?php endforeach; else: ?>
                    <tr><td colspan="2">No add-ons yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3 style="margin-top:24px;">Add a New Add-on</h3>
        <form method="post" style="max-width:760px;background:#fff;border:1px solid #ccd0d4;border-radius:6px;padding:18px;">
            <?php wp_nonce_field('oracle_booking_pricing_action'); ?>
            <input type="hidden" name="pricing_action" value="add_addon">
            <table class="form-table" style="margin:0;">
                <tr>
                    <th style="width:140px;"><label>Name</label></th>
                    <td><input type="text" name="name" class="regular-text" placeholder="e.g. Bristol Airport"></td>
                </tr>
                <tr>
                    <th><label>Price (£)</label></th>
                    <td><input type="number" step="0.01" min="0" name="price" placeholder="e.g. 9.00"></td>
                </tr>
            </table>
            <p><button type="submit" class="button button-primary">Add Add-on</button></p>
        </form>
    </div>
    <?php
}
