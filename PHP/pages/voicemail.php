<?php
declare(strict_types=1);

$crumbs = [[__('nav_voicemail', 'Voicemail'), null]];
?>
<div class="page-head">
  <div>
    <h1 class="page-title"><?= __('nav_voicemail', 'Voicemail') ?></h1>
    <p class="page-sub"><?= __('voicemail_admin_sub', 'Gestiona los mensajes de voz de los oyentes.') ?></p>
  </div>
</div>
<?php
$opcionesPath = __DIR__ . '/../plugins/voicemail/opciones.php';
if (is_file($opcionesPath)) {
    require $opcionesPath;
} else {
    echo '<div class="card" style="padding:20px"><p>Plugin Voicemail no encontrado.</p></div>';
}
