<?php
if (! defined('ABSPATH')) exit;

/**
 * Rough UK bounding box check (mirrors the front-end autocomplete's
 * viewbox). Not a precise polygon of UK borders, but enough to catch
 * addresses far outside Great Britain / Northern Ireland.
 */
function oracle_booking_is_in_uk($lat, $lng)
{
    if (! $lat || ! $lng) return false;
    return $lat >= 49.8 && $lat <= 60.9 && $lng >= -8.7 && $lng <= 1.8;
}

function oracle_booking_handle_ajax_submit()
{
    check_ajax_referer('oracle_booking_nonce', 'nonce');

    global $wpdb;
    $table = $wpdb->prefix . ORACLE_BOOKING_TABLE;

    $full_name = sanitize_text_field($_POST['full_name'] ?? '');
    $phone     = sanitize_text_field($_POST['phone'] ?? '');
    $email     = sanitize_email($_POST['email'] ?? '');
    $pickup    = sanitize_text_field($_POST['pickup_address'] ?? '');
    $dest      = sanitize_text_field($_POST['destination'] ?? '');
    $vehicle   = sanitize_text_field($_POST['vehicle'] ?? '');

    // Basic required-field validation
    if (! $full_name || ! $phone || ! is_email($email) || ! $pickup || ! $dest || ! $vehicle) {
        wp_send_json_error(['message' => 'Please fill in all required fields with valid information.'], 400);
    }

    // Enforce UK-only pickup/destination server-side (roughly the same
    // bounding box the front-end autocomplete is restricted to), so this
    // can't be bypassed by submitting the AJAX request directly.
    $pickup_lat = (float) ($_POST['pickup_lat'] ?? 0);
    $pickup_lng = (float) ($_POST['pickup_lng'] ?? 0);
    $dest_lat   = (float) ($_POST['destination_lat'] ?? 0);
    $dest_lng   = (float) ($_POST['destination_lng'] ?? 0);

    if (! oracle_booking_is_in_uk($pickup_lat, $pickup_lng) || ! oracle_booking_is_in_uk($dest_lat, $dest_lng)) {
        wp_send_json_error(['message' => 'Sorry, this service is only available for locations within the United Kingdom. Please select both addresses from the suggestion list.'], 400);
    }

    // Look up the per-mile rate for the chosen vehicle (never trust the
    // client-submitted rate/fare figures on their own — recompute server
    // side from the distance so a tampered request can't undercharge).
    $vehicle_rate = 0;
    foreach (oracle_booking_vehicle_options() as $v) {
        if ($v['name'] === $vehicle) {
            $vehicle_rate = (float) $v['rate'];
            break;
        }
    }
    $vehicle_price = $vehicle_rate ? ('£' . number_format($vehicle_rate, 2) . ' / mile') : '';

    // Validate and total the selected airport add-ons server side.
    $available_addons = oracle_booking_airport_addons();
    $submitted_addons  = isset($_POST['addons']) && is_array($_POST['addons']) ? array_map('sanitize_text_field', $_POST['addons']) : [];
    $addon_names  = [];
    $addons_total = 0;
    foreach ($available_addons as $a) {
        if (in_array($a['id'], $submitted_addons, true)) {
            $addon_names[] = $a['name'] . ' (£' . number_format($a['price'], 2) . ')';
            $addons_total += $a['price'];
        }
    }

    $distance_miles = max(0, (float) sanitize_text_field($_POST['distance_miles'] ?? 0));
    $base_fare       = round($distance_miles * $vehicle_rate, 2);
    $addons_total    = round($addons_total, 2);
    $total_price     = round($base_fare + $addons_total, 2);

    $data = [
        'reference'        => '', // filled after insert
        'journey_type'     => sanitize_text_field($_POST['journey_type'] ?? ''),
        'passengers'       => intval($_POST['passengers'] ?? 1),
        'pickup_address'   => $pickup,
        'pickup_lat'       => sanitize_text_field($_POST['pickup_lat'] ?? ''),
        'pickup_lng'       => sanitize_text_field($_POST['pickup_lng'] ?? ''),
        'destination'      => $dest,
        'destination_lat'  => sanitize_text_field($_POST['destination_lat'] ?? ''),
        'destination_lng'  => sanitize_text_field($_POST['destination_lng'] ?? ''),
        'pickup_date'      => sanitize_text_field($_POST['pickup_date'] ?? ''),
        'pickup_time'      => sanitize_text_field($_POST['pickup_time'] ?? ''),
        'return_date'      => sanitize_text_field($_POST['return_date'] ?? '') ?: null,
        'return_time'      => sanitize_text_field($_POST['return_time'] ?? '') ?: null,
        'suitcases'        => intval($_POST['suitcases'] ?? 0),
        'flight_number'    => sanitize_text_field($_POST['flight_number'] ?? ''),
        'vehicle'          => $vehicle,
        'vehicle_price'    => $vehicle_price,
        'vehicle_rate'     => $vehicle_rate,
        'distance_miles'   => $distance_miles,
        'base_fare'        => $base_fare,
        'addons'           => implode(', ', $addon_names),
        'addons_total'     => $addons_total,
        'total_price'      => $total_price,
        'special_requests' => sanitize_textarea_field($_POST['special_requests'] ?? ''),
        'full_name'        => $full_name,
        'phone'            => $phone,
        'email'            => $email,
        'status'           => 'new',
        'created_at'       => current_time('mysql'),
    ];

    $inserted = $wpdb->insert($table, $data);

    if (false === $inserted) {
        wp_send_json_error(['message' => 'Something went wrong saving your booking. Please try again.'], 500);
    }

    $booking_id      = $wpdb->insert_id;
    $reference       = oracle_booking_generate_reference($booking_id);
    $wpdb->update($table, ['reference' => $reference], ['id' => $booking_id]);

    $data['id']        = $booking_id;
    $data['reference'] = $reference;

    // Notify the admin immediately at get_option('admin_email') so the lead can be reviewed.
    oracle_booking_send_admin_notification($data);

    // Send an immediate acknowledgment receipt to the customer's email address.
    oracle_booking_send_customer_acknowledgment($data);

    wp_send_json_success([
        'message'   => 'Booking received.',
        'reference' => $reference,
    ]);
}
add_action('wp_ajax_oracle_booking_submit', 'oracle_booking_handle_ajax_submit');
add_action('wp_ajax_nopriv_oracle_booking_submit', 'oracle_booking_handle_ajax_submit');
