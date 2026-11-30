<?php
/**
 * Sincroniza, en los dos sentidos, la opcion "Newsletter mensual" de "Mis envios"
 * con el campo de Profile Builder `quiero_estar_informado_1`.
 *
 *  - Mis envios -> perfil: al guardar "Mis envios" (ajax_customer_subscriptions.php) se disparan
 *    las acciones aemi_customer_subscriptions__newsletter_mensual_active / _cancel, que ponen el
 *    campo del perfil en su valor "si" / "no".
 *  - Perfil -> Mis envios: cuando cambia el metadato quiero_estar_informado_1 (registro, edicion de
 *    perfil, wp-admin, importaciones) se anade o quita newsletter_mensual de `customer_subscriptions`.
 *    "Recordatorios formaciones" (newsletter_formaciones) va acoplada: siempre con el mismo valor.
 *  - Usuarios antiguos: si nunca han guardado "Mis envios" (no existe `customer_subscriptions`) y su
 *    campo del perfil es "si", se inicializa al abrir la pagina para que no aparezca como "No".
 *
 * Los valores "si"/"no" se leen de la definicion del campo en Profile Builder (wppb_manage_fields),
 * no estan fijos en el codigo.
 *
 * HubSpot: cada cambio del campo del perfil (venga de donde venga, incluido Mis envios) se envia a la
 * propiedad `subscription_to_aemi_news` del contacto (Yes / No). El envio se hace al final de la
 * peticion (shutdown) y una sola vez por usuario, con el ultimo valor. No se envia en WP-CLI ni
 * durante importaciones (WP_IMPORTING); se puede desactivar con el filtro
 * `aemi_newsletter_send_to_hubspot`.
 *
 * No dispara las acciones de ActiveCampaign (aemi_customer_subscriptions__*_active/_cancel) cuando el
 * cambio viene del perfil: solo mantiene coherentes los dos almacenes.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('AEMI_NEWSLETTER_OPTION_ID')) {
    define('AEMI_NEWSLETTER_OPTION_ID', 'newsletter_mensual');
}
if (!defined('AEMI_NEWSLETTER_PROFILE_META')) {
    define('AEMI_NEWSLETTER_PROFILE_META', 'quiero_estar_informado_1');
}
// Opciones de "Mis envios" que siempre tienen el mismo valor que el campo del perfil.
// "Recordatorios formaciones" no se muestra en la pagina y sigue a la newsletter mensual.
if (!defined('AEMI_NEWSLETTER_LINKED_IDS')) {
    define('AEMI_NEWSLETTER_LINKED_IDS', 'newsletter_mensual,newsletter_formaciones');
}
// Propiedad de contacto en HubSpot (enumeracion con valores exactos "Yes" / "No").
if (!defined('AEMI_NEWSLETTER_HS_PROP')) {
    define('AEMI_NEWSLETTER_HS_PROP', 'subscription_to_aemi_news');
}

/**
 * Valores "si" y "no" del campo de Profile Builder.
 * Se toman de sus opciones (la primera afirmativa es "si", la primera restante es "no").
 *
 * @return array ['yes' => string, 'no' => string]
 */
function aemi_newsletter_profile_values() {
    $affirmative = array('yes', 'sí', 'si', 'true', '1', 'on');
    $values      = array('yes' => 'Yes', 'no' => 'No');

    $fields = get_option('wppb_manage_fields');
    if (!is_array($fields)) {
        return $values;
    }

    foreach ($fields as $field) {
        if (($field['meta-name'] ?? '') !== AEMI_NEWSLETTER_PROFILE_META || empty($field['options'])) {
            continue;
        }
        $options = array_map('trim', explode(',', $field['options']));
        $yes     = null;
        $no      = null;
        foreach ($options as $option) {
            if ($yes === null && in_array(mb_strtolower($option), $affirmative, true)) {
                $yes = $option;
            } elseif ($no === null) {
                $no = $option;
            }
        }
        if ($yes !== null) {
            $values['yes'] = $yes;
        }
        if ($no !== null) {
            $values['no'] = $no;
        }
        break;
    }

    return $values;
}

/**
 * Interpreta el valor del perfil: true = quiere newsletter, false = no, null = sin respuesta clara.
 */
function aemi_newsletter_profile_is_yes($value) {
    if (is_array($value)) {
        $value = reset($value);
    }
    $value = mb_strtolower(trim((string) $value));
    if ($value === '') {
        return null;
    }
    $values = aemi_newsletter_profile_values();
    if ($value === mb_strtolower($values['yes']) || in_array($value, array('yes', 'sí', 'si', 'true', '1', 'on'), true)) {
        return true;
    }
    if ($value === mb_strtolower($values['no']) || in_array($value, array('no', 'false', '0', 'off'), true)) {
        return false;
    }
    return null;
}

/**
 * Opciones marcadas en "Mis envios". Formato del metadato: serialize([[id, id, ...]]).
 *
 * @return string[]
 */
function aemi_customer_subscriptions_get($user_id) {
    $raw = get_user_meta($user_id, 'customer_subscriptions', true);
    if (!$raw || !is_string($raw)) {
        return array();
    }
    $data = @unserialize($raw, array('allowed_classes' => false));
    return (is_array($data) && isset($data[0]) && is_array($data[0])) ? array_values($data[0]) : array();
}

function aemi_customer_subscriptions_set($user_id, array $ids) {
    $ids = array_values(array_unique($ids));
    update_user_meta($user_id, 'customer_subscriptions', $ids ? serialize(array($ids)) : '');
}

/**
 * Perfil -> Mis envios.
 */
function aemi_newsletter_sync_profile_to_subscriptions($user_id, $value = null, $only_if_missing = false) {
    static $running = false;
    if ($running) {
        return;
    }

    if ($only_if_missing && metadata_exists('user', $user_id, 'customer_subscriptions')) {
        return;
    }

    $wants = aemi_newsletter_profile_is_yes($value !== null ? $value : get_user_meta($user_id, AEMI_NEWSLETTER_PROFILE_META, true));
    if ($wants === null) {
        return;
    }

    $linked  = explode(',', AEMI_NEWSLETTER_LINKED_IDS);
    $current = aemi_customer_subscriptions_get($user_id);
    $present = array_intersect($linked, $current);

    // Coherente = todas las opciones acopladas marcadas (si quiere) o ninguna (si no quiere).
    if ($wants ? count($present) === count($linked) : count($present) === 0) {
        return;
    }

    $running = true;
    $new = $wants
        ? array_merge($current, $linked)
        : array_values(array_diff($current, $linked));
    aemi_customer_subscriptions_set($user_id, $new);
    $running = false;
}

/**
 * Mis envios -> perfil.
 */
function aemi_newsletter_sync_subscriptions_to_profile($user_id, $wants) {
    static $running = false;
    if ($running) {
        return;
    }

    $values = aemi_newsletter_profile_values();
    $target = $wants ? $values['yes'] : $values['no'];

    if ((string) get_user_meta($user_id, AEMI_NEWSLETTER_PROFILE_META, true) === (string) $target) {
        return;
    }

    $running = true;
    update_user_meta($user_id, AEMI_NEWSLETTER_PROFILE_META, $target);
    $running = false;
}

/**
 * HubSpot: cola por usuario y envio en shutdown (una llamada por usuario con el ultimo valor).
 */
function aemi_newsletter_queue_hubspot($user_id, $wants) {
    if ((defined('WP_CLI') && WP_CLI) || defined('WP_IMPORTING') || !apply_filters('aemi_newsletter_send_to_hubspot', true, $user_id, $wants)) {
        return;
    }
    $GLOBALS['aemi_newsletter_hs_queue'][$user_id] = (bool) $wants;
    if (empty($GLOBALS['aemi_newsletter_hs_hooked'])) {
        $GLOBALS['aemi_newsletter_hs_hooked'] = true;
        add_action('shutdown', 'aemi_newsletter_flush_hubspot');
    }
}

function aemi_newsletter_flush_hubspot() {
    $GLOBALS['aemi_newsletter_hs_hooked'] = false;
    if (empty($GLOBALS['aemi_newsletter_hs_queue']) || !class_exists('MGMIT_HS_Contacts')) {
        return;
    }
    $queue = $GLOBALS['aemi_newsletter_hs_queue'];
    $GLOBALS['aemi_newsletter_hs_queue'] = array();

    foreach ($queue as $user_id => $wants) {
        $user = get_userdata($user_id);
        if (!$user || !is_email($user->user_email)) {
            continue;
        }
        $ok = MGMIT_HS_Contacts::upsert($user->user_email, array(
            AEMI_NEWSLETTER_HS_PROP => $wants ? 'Yes' : 'No',
        ));
        // MGMIT_HS_Contacts::log() solo escribe con WP_DEBUG; sin esto los fallos pasarian desapercibidos.
        if (!$ok) {
            error_log('[aemi-newsletter] upsert a HubSpot fallo para user_id=' . $user_id . ' prop=' . AEMI_NEWSLETTER_HS_PROP . ' valor=' . ($wants ? 'Yes' : 'No'));
        }
    }
}

// Mis envios -> perfil (las acciones se disparan al guardar la pagina, una por cada opcion).
add_action('aemi_customer_subscriptions__' . AEMI_NEWSLETTER_OPTION_ID . '_active', function ($user_id) {
    aemi_newsletter_sync_subscriptions_to_profile((int) $user_id, true);
}, 5);
add_action('aemi_customer_subscriptions__' . AEMI_NEWSLETTER_OPTION_ID . '_cancel', function ($user_id) {
    aemi_newsletter_sync_subscriptions_to_profile((int) $user_id, false);
}, 5);

// Perfil -> Mis envios: cualquier cambio del metadato (registro, edicion de perfil, admin, importaciones).
$aemi_newsletter_on_meta_change = function ($meta_id, $user_id, $meta_key, $meta_value) {
    if ($meta_key !== AEMI_NEWSLETTER_PROFILE_META) {
        return;
    }
    $user_id = (int) $user_id;
    aemi_newsletter_sync_profile_to_subscriptions($user_id, $meta_value);

    // HubSpot: tambien cuando el cambio viene de Mis envios (que actualiza este mismo metadato).
    $wants = aemi_newsletter_profile_is_yes($meta_value);
    if ($wants !== null) {
        aemi_newsletter_queue_hubspot($user_id, $wants);
    }
};
add_action('added_user_meta', $aemi_newsletter_on_meta_change, 10, 4);
add_action('updated_user_meta', $aemi_newsletter_on_meta_change, 10, 4);

// Usuarios antiguos: inicializar "Mis envios" desde el perfil la primera vez que abren la pagina.
add_action('woocommerce_account_subscriptions_endpoint', function () {
    if (is_user_logged_in()) {
        aemi_newsletter_sync_profile_to_subscriptions(get_current_user_id(), null, true);
    }
}, 5);
