# Changelog

## 2026-12-18
- aemi-env: portada del area privada (`front-page.php`). Nueva seccion `AemiProBanner` debajo de
  `WrapperSection`/`HeroCards`: titulo "Contenido para farmacias", banner de farmacias (WebP en
  `assets/images/banner-farmacias-espacio-pro-aemi.webp`, adaptable; en movil se recorta al texto) y boton
  "Acceder al contenido" hacia `https://prospace.aemi.es/wikimi/?category=farmacias`. Estilos al final de
  `assets/css/styles.css`.

## 2026-11-30
- Se versiona el mu-plugin `wp-content/mu-plugins/aemi-profile-step2.php` (formulario "perfil paso 2": puerta
  de redireccion, restriccion de campos de Profile Builder y adaptador `profile_builder_edit` para
  hubspot-mapper). Hasta ahora estaba sin seguir y habia que subirlo a mano. Solo se versiona ese fichero:
  `mu-plugins/` tambien contiene `mu-plugin-envixo-custom-fields.php`, que no es del proyecto, asi que se anade
  por ruta y no la carpeta entera. Se anade `*.OLD.php` al `.gitignore`.
- aemi-env: modal de primer acceso (`core/first-access-login-steps-modal.php`).
  Los pasos 1 y 2 (tipo de interes y areas de interes) los sustituye el formulario "perfil paso 2"
  (mu-plugin `aemi-profile-step2.php`, fuera de git). La modal no se muestra mientras el usuario este en
  el paso 1 o 2, y solo la ven los usuarios de nuevo registro (metadato `aemi_step2_required = 1`);
  los usuarios anteriores se dan por validos. Al completar el paso 2 el usuario continua en el paso 3
  (mensaje) y 4 (video).
  Efecto: ya no se disparan `activecampaign_update_insterest_type` ni `activecampaign_update_insterest`,
  por lo que el snippet `custom-hubspot-integration/first-access-interests.php` deja de ejecutarse.
- aemi-env: sincronizacion de "Newsletter mensual" (Mis envios) con el campo de Profile Builder
  `quiero_estar_informado_1` en los dos sentidos
  (`core/subscriptions/sync-newsletter-with-profile.php`). Cada cambio del campo se envia tambien a
  HubSpot (`subscription_to_aemi_news`, valores Yes/No) al final de la peticion y una vez por usuario;
  no se envia en WP-CLI ni con `WP_IMPORTING` (filtro `aemi_newsletter_send_to_hubspot` para desactivarlo).
  Los usuarios antiguos se inicializan desde el perfil solo si nunca han guardado "Mis envios".
  No se dispara ActiveCampaign cuando el cambio viene del perfil.
- aemi-env: "Mis envios" (`woocommerce/myaccount/subscriptions.php`) solo muestra "Newsletter mensual".
  "Recordatorios formaciones" deja de mostrarse (`'hidden' => true` en `aemi_subscriptions_options()`) y
  siempre toma el mismo valor que la newsletter mensual: al guardar "Mis envios"
  (`ajax_customer_subscriptions.php`) y al sincronizar desde el perfil. Se mantiene como opcion, por lo que
  sus acciones `aemi_customer_subscriptions__newsletter_formaciones_active/_cancel` (ActiveCampaign) se siguen
  disparando. Se elimina "Newsletter ICoMI": desaparecen sus acciones
  `aemi_customer_subscriptions__newsletter_icomi_*` y, si hay reglas de ActiveCampaign configuradas sobre ellas,
  quedan sin efecto. Los datos ya guardados en `customer_subscriptions` no se migran en masa.
- aemi-env: se oculta la pestana "Mis intereses" del menu de Mi cuenta
  (`aemi_reorder_my_account_menu()` en `core/woocommerce/woocommerce_general_filters_replace_and_remove.php`),
  porque ese dato se rellenó con anterioridad. No se elimina: para volver a mostrarla,
  `add_filter( 'aemi_show_my_account_interests_tab', '__return_true' );`. El endpoint `interests`, su
  plantilla y `core/interests/` siguen intactos (la URL directa `/mi-cuenta/interests/` sigue respondiendo).

## 2026-11-19
- aemi-env: pagina de registro (`template-page-register.php` + `assets/css/styles.css`).
  Panel azul lateral sin triangulo ni cruces, con el logo AEMI (blanco/naranja) centrado arriba
  y el texto "Tienes una cuenta" mas abajo. En movil: logo centrado, "Espacio profesional",
  texto "Ya tienes una cuenta? Iniciar sesion" (enlace #ff8200), formulario desplazado hacia
  abajo y boton de acceso debajo del formulario.
  Labels flotantes de Profile Builder en movil: 13px y hasta dos lineas para que no se salgan
  del campo.

## 2026-11-11
- Se anade `.gitignore` en la raiz del repo: ignora `wp-config.php`, `.env`, volcados
  `*.sql`/`*.sql.gz`, `*.log`, `*.zip`, `/backup/`, `/wp-content/ai1wm-backups/`,
  `.DS_Store` y `.bash_history`.
  Motivo: el repo se separo de un repo comun con otros proyectos y quedaban sin versionar
  ficheros sensibles que un `git add .` habria subido a GitHub.
  Limite: solo afecta a ficheros aun no versionados; si algo sensible ya se hubiera
  commiteado habria que sacarlo del indice (`git rm --cached`).
  Prueba: `git status` ya no muestra esos ficheros y `git check-ignore -v wp-config.php`
  indica la regla que lo ignora.
