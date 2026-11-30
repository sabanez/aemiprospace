<?php
/**
 * Plugin Name: AEMI - Perfil paso 2 (Profile Builder)
 * Description: Tras el registro, obliga al usuario a completar un segundo formulario con campos
 *              extra de perfil. El formulario ES el [wppb-edit-profile] de Profile Builder
 *              restringido a un subconjunto de campos: tipos, opciones, etiquetas, validacion,
 *              logica condicional y guardado los gestiona Profile Builder (fuente unica de verdad).
 *              El envio a HubSpot lo hace hubspot-mapper mediante un adaptador nuevo.
 * Version:     2.0.0
 *
 * FLUJO
 *  1. user_register             -> marca al usuario nuevo con AEMI_STEP2_REQUIRED_META = 1.
 *  2. template_redirect         -> si esta logueado, requerido y no completado, redirige a la
 *                                  pagina del paso 2 (no se puede saltar).
 *  3. wppb_change_form_fields   -> en esa pagina, el formulario solo muestra los campos del paso 2.
 *  4. wppb_edit_profile_success -> marca completado; hubspot-mapper envia a HubSpot.
 *
 * PAGINA: crear una pagina con slug AEMI_STEP2_PAGE_SLUG y este contenido:
 *   [wppb-edit-profile redirect_url="/mi-cuenta/"]
 *
 * QUIEN LO VE: solo usuarios de nuevo registro (marca "requerido"). Los usuarios antiguos se dan por
 * validos: ni formulario ni modal. Sustituye los pasos 1-2 del modal de primer acceso del tema; los
 * pasos 3-4 (mensaje y video) se mantienen, tambien solo para registros nuevos.
 */

defined('ABSPATH') || exit;

/* ---------------------------------------------------------------------------
 * CONFIGURACION
 * ------------------------------------------------------------------------- */

const AEMI_STEP2_PAGE_SLUG      = 'completa-tu-perfil';
const AEMI_STEP2_REQUIRED_META  = 'aemi_step2_required';
const AEMI_STEP2_COMPLETED_META = 'aemi_step2_completed';

/**
 * meta-names de Profile Builder que se muestran en el paso 2.
 * Para anadir un campo: crearlo en Profile Builder y anadir aqui su meta-name.
 */
function aemi_step2_fields() {
    return apply_filters('aemi_step2_fields', array(
        'custom_field_1',
        'profesion_1',
        'especialidad_principal',
        'otros_profesionales',
        'use_of_microimmunotherapy',
        'cliente_areas_of_interest',
        'clientes_par_quels_services_de_l_institut_etes_vous_interesse___ok',
        'address',
        'city',
        'zip',
        'country_of_the_contact',
        'origin',
        'hs_language',
    ));
}

// Campos del arbol profesional: solo para sanitarios (eres_sanitario_1 = "Sí", campo del paso 1).
const AEMI_STEP2_PROFESSIONAL_FIELDS = array('profesion_1', 'especialidad_principal', 'otros_profesionales');

/* ---------------------------------------------------------------------------
 * HELPERS
 * ------------------------------------------------------------------------- */

function aemi_step2_page() {
    static $page = null;
    if ($page === null) {
        $page = get_page_by_path(AEMI_STEP2_PAGE_SLUG) ?: false;
    }
    return $page;
}

function aemi_step2_gate_enabled() {
    return aemi_step2_page() instanceof WP_Post;
}

/**
 * Paso actual del modal de primer acceso del tema (core/first-access-login-steps-modal.php):
 * 1-2 = datos (los sustituye este formulario), 3 = mensaje, 4 = video, 5 = concluido.
 */
function aemi_step2_modal_step($user_id) {
    if (class_exists('AEMIFirstAccessLoginStepsModal')) {
        return (int) AEMIFirstAccessLoginStepsModal::get_user_current_step($user_id);
    }
    return (int) (get_user_meta($user_id, '_current_user_step', true) ?: 1);
}

/**
 * Pendiente solo para usuarios de nuevo registro (marca aemi_step2_required) que aun no lo completaron.
 * Los usuarios anteriores al despliegue se dan por validos: no tienen la marca.
 */
function aemi_step2_user_pending($user_id) {
    return get_user_meta($user_id, AEMI_STEP2_REQUIRED_META, true) === '1'
        && !get_user_meta($user_id, AEMI_STEP2_COMPLETED_META, true);
}

/**
 * Oculta el arbol profesional solo si el usuario respondio explicitamente "No".
 * Si esta vacio (usuario de prueba, admin, antiguo) se muestra: en el registro el campo es obligatorio,
 * asi que un registro real siempre tiene valor.
 */
function aemi_step2_is_sanitario($user_id) {
    return get_user_meta($user_id, 'eres_sanitario_1', true) !== 'No';
}

/**
 * ¿La peticion actual es la pagina del paso 2 (o una llamada AJAX hecha desde ella)?
 * Se basa en la URL y no en is_page() porque Profile Builder lee 'wppb_manage_fields' muy pronto
 * (antes de que WP resuelva la consulta) y porque su AJAX de logica condicional corre en admin-ajax.php.
 */
function aemi_step2_on_page() {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $url = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    if (!empty($_SERVER['HTTP_REFERER']) && strpos($url, 'admin-ajax.php') !== false) {
        $url = $_SERVER['HTTP_REFERER'];
    }
    $path  = trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
    $slug  = $path === '' ? '' : basename($path);
    $cache = ($slug === AEMI_STEP2_PAGE_SLUG);
    return $cache;
}

/* ---------------------------------------------------------------------------
 * 0. Ganchos de estilo: clase en <body> y contenedor propio alrededor del formulario
 *    (CSS: .aemi-step2 ... en wp-content/themes/aemi-env/assets/css/styles.css)
 * ------------------------------------------------------------------------- */

add_filter('body_class', function ($classes) {
    if (aemi_step2_on_page()) {
        $classes[] = 'aemi-step2';
    }
    return $classes;
});

add_filter('the_content', function ($content) {
    if (aemi_step2_on_page() && in_the_loop() && is_main_query()) {
        return '<div class="aemi-step2-wrapper">' . $content . '</div>';
    }
    return $content;
}, 20);

/* ---------------------------------------------------------------------------
 * 1. Marcar usuarios nuevos como "pendientes de paso 2"
 * ------------------------------------------------------------------------- */

add_action('user_register', function ($user_id) {
    // No marcar usuarios creados desde wp-admin ni por WP-CLI (altas manuales, importaciones).
    if ((is_admin() && !wp_doing_ajax()) || (defined('WP_CLI') && WP_CLI)) {
        return;
    }
    update_user_meta($user_id, AEMI_STEP2_REQUIRED_META, '1');
}, 5);

/* ---------------------------------------------------------------------------
 * 2. Puerta: redirigir hasta completar el paso 2
 * ------------------------------------------------------------------------- */

add_action('template_redirect', function () {
    if (!is_user_logged_in() || !aemi_step2_gate_enabled()) {
        return;
    }
    if (wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
        return;
    }
    $user_id = get_current_user_id();
    if (current_user_can('manage_options') || !aemi_step2_user_pending($user_id)) {
        return;
    }
    if (aemi_step2_on_page()) {
        nocache_headers(); // pagina con datos del usuario: sin cache
        return;
    }
    wp_safe_redirect(get_permalink(aemi_step2_page()));
    exit;
});

/* ---------------------------------------------------------------------------
 * 3. Restringir los campos de PB a los del paso 2 (solo en la pagina del paso 2)
 *
 * Se filtra la OPCION 'wppb_manage_fields' (no solo el formulario) porque el JS de logica
 * condicional de PB (add-on Hobbyist/Pro) se genera a partir de la opcion sin filtrar y, si
 * conservara la regla "eres_sanitario_1 = Sí", ocultaria los campos profesionales (ese campo
 * no esta en este formulario).
 *   - Aqui no se conoce aun al usuario (la opcion se lee en la carga de plugins): solo se
 *     restringe la lista y se quitan las reglas que dependen de eres_sanitario_1.
 *   - La decision "es sanitario" se aplica despues, en wppb_change_form_fields.
 * ------------------------------------------------------------------------- */

function aemi_step2_filter_option($fields) {
    if (!is_array($fields) || is_admin() && !wp_doing_ajax() || !aemi_step2_on_page()) {
        return $fields;
    }

    $allowed  = aemi_step2_fields();
    $kept_ids = array(); // ids de los campos que SI estan en el paso 2
    foreach ($fields as $f) {
        if (in_array($f['meta-name'] ?? '', $allowed, true)) {
            $kept_ids[] = (string) $f['id'];
        }
    }

    $out = array();
    foreach ($fields as $field) {
        if (!in_array($field['meta-name'] ?? '', $allowed, true)) {
            continue;
        }
        if (($field['conditional-logic-enabled'] ?? '') === 'yes' && !empty($field['conditional-logic'])) {
            $logic      = $field['conditional-logic'];
            $was_string = is_string($logic);
            if ($was_string) {
                $logic = json_decode($logic, true);
            }
            if (is_array($logic) && !empty($logic['rules'])) {
                // Una regla que depende de un campo ausente del paso 2 nunca se cumpliria y
                // ocultaria el campo: se descarta.
                $logic['rules'] = array_filter($logic['rules'], function ($rule) use ($kept_ids) {
                    return in_array((string) ($rule['field'] ?? ''), $kept_ids, true);
                });
                if (empty($logic['rules'])) {
                    $field['conditional-logic-enabled'] = '';
                    $field['conditional-logic']         = '';
                } else {
                    $field['conditional-logic'] = $was_string ? wp_json_encode($logic) : $logic;
                }
            }
        }
        $out[] = $field;
    }
    return $out;
}
add_filter('option_wppb_manage_fields', 'aemi_step2_filter_option');

// Quitar el selector "editar otro usuario" de PB (solo lo ven admins): el paso 2 es siempre del propio usuario.
add_filter('wppb_display_edit_other_users_dropdown', function ($display) {
    return aemi_step2_on_page() ? false : $display;
});

/**
 * El add-on de formularios multiples de PB (wppb_multiple_forms_change_fields, prio 10) puede dejar
 * fuera campos de la lista (comprobado: recibia 13 y devolvia 11, sin los dos campos de clientes).
 * Se guarda la lista tal como llega (prio 5) y, tras ese callback (prio 15), se vuelven a anadir los
 * campos del paso 2 que haya quitado.
 */
function aemi_step2_is_step2_form($fields, $args) {
    return is_array($fields) && is_array($args)
        && ($args['form_type'] ?? '') === 'edit_profile'
        && aemi_step2_on_page() && is_user_logged_in();
}

add_filter('wppb_change_form_fields', function ($fields, $args) {
    if (aemi_step2_is_step2_form($fields, $args)) {
        $GLOBALS['aemi_step2_snapshot'] = $fields;
    }
    return $fields;
}, 5, 2);

add_filter('wppb_change_form_fields', function ($fields, $args) {
    if (!aemi_step2_is_step2_form($fields, $args) || empty($GLOBALS['aemi_step2_snapshot'])) {
        return $fields;
    }
    $allowed = aemi_step2_fields();
    $present = array();
    foreach ($fields as $f) {
        $present[] = $f['meta-name'] ?? '';
    }
    foreach ($GLOBALS['aemi_step2_snapshot'] as $f) {
        $meta = $f['meta-name'] ?? '';
        if ($meta !== '' && in_array($meta, $allowed, true) && !in_array($meta, $present, true)) {
            $fields[] = $f;
        }
    }
    return $fields;
}, 15, 2);

// Otros add-ons (p.ej. Two-Factor Authentication) inyectan campos propios en el formulario de edicion
// justo antes de pintarlo. En el paso 2 solo deben salir los campos de la lista.
add_filter('wppb_filter_form_args_before_output', function ($args) {
    if (!is_array($args) || empty($args['form_fields']) || ($args['form_type'] ?? '') !== 'edit_profile' || !aemi_step2_on_page()) {
        return $args;
    }
    $allowed = aemi_step2_fields();
    $args['form_fields'] = array_values(array_filter($args['form_fields'], function ($f) use ($allowed) {
        return in_array($f['meta-name'] ?? '', $allowed, true);
    }));
    return $args;
}, 20);

// Usuario ya conocido: los no sanitarios no ven el arbol profesional.
add_filter('wppb_change_form_fields', function ($fields, $args) {
    if (!is_array($fields) || !aemi_step2_on_page() || !is_user_logged_in()) {
        return $fields;
    }
    if (aemi_step2_is_sanitario(get_current_user_id())) {
        return $fields;
    }
    return array_values(array_filter($fields, function ($field) {
        return !in_array($field['meta-name'] ?? '', AEMI_STEP2_PROFESSIONAL_FIELDS, true);
    }));
}, 20, 2);

/* ---------------------------------------------------------------------------
 * 4. Completado + HubSpot
 * ------------------------------------------------------------------------- */

add_action('wppb_edit_profile_success', function ($request, $form_name, $user_id) {
    if (!aemi_step2_on_page() || (int) $user_id !== get_current_user_id()) {
        return;
    }
    update_user_meta($user_id, AEMI_STEP2_COMPLETED_META, current_time('mysql'));

    // Sustituye los pasos 1-2 del modal de primer acceso: el usuario continua en el paso 3 (mensaje de
    // bienvenida) y 4 (video). Si ya estaba en 3 o mas, no se retrocede.
    if (aemi_step2_modal_step($user_id) < 3) {
        update_user_meta($user_id, '_current_user_step', 3);
    }
}, 5, 3);

// Adaptador nuevo para hubspot-mapper: se selecciona como origen en su admin.
add_filter('mgmit_mapper_adapters', function ($adapters) {
    $adapters['profile_builder_edit'] = array(
        'label'    => 'Profile Builder - edición de perfil (paso 2)',
        'hook'     => 'wppb_edit_profile_success',
        'priority' => 20, // despues de marcar completado (5)
        'args'     => 3,
        'resolver' => 'aemi_step2_hubspot_resolver',
    );
    return $adapters;
});

/**
 * Datos para HubSpot: lo enviado en el formulario + identidad tomada del usuario (no del navegador),
 * para que HubSpot actualice el mismo contacto del registro.
 */
function aemi_step2_hubspot_resolver($hook_args) {
    $data    = (isset($hook_args[0]) && is_array($hook_args[0])) ? wp_unslash($hook_args[0]) : array();
    $user_id = isset($hook_args[2]) ? (int) $hook_args[2] : 0;
    $user    = $user_id ? get_userdata($user_id) : false;
    if ($user) {
        $data['email']      = $user->user_email;
        $data['first_name'] = get_user_meta($user_id, 'first_name', true);
        $data['last_name']  = get_user_meta($user_id, 'last_name', true);
    }
    return $data;
}

/* ---------------------------------------------------------------------------
 * 5. Pharmacies => marcar Pharmacist (misma regla que el registro, ver functions.php del tema)
 * ------------------------------------------------------------------------- */

add_action('wp_footer', function () {
    if (!aemi_step2_on_page()) {
        return;
    }
    ?>
    <script>
    (function () {
        function init() {
            var form = document.getElementById('wppb-edit-user');
            if (!form) return;
            function check() {
                var ph = form.querySelector('input[name="especialidad_principal[]"][value="Pharmacist"]');
                if (ph && !ph.checked) {
                    ph.checked = true;
                    ph.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
            function sync() {
                var sel = form.querySelector('input[name="profesion_1"]:checked');
                if (!sel || sel.value !== 'Pharmacies') return;
                [0, 100, 300, 800].forEach(function (ms) { setTimeout(check, ms); });
            }
            form.addEventListener('change', function (e) { if (e.target.name === 'profesion_1') sync(); });
            sync();
        }
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
    })();
    </script>
    <?php
});
