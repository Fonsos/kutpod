<?php
declare(strict_types=1);

$crumbs = [[__('nav_clips', 'Clips de Audio'), null]];
?>
<div class="page-head">
  <div>
    <h1 class="page-title"><?= __('nav_clips', 'Clips de Audio') ?></h1>
    <p class="page-sub"><?= __('clips_admin_sub', 'Gestiona, edita y comparte los clips de audio generados.') ?></p>
  </div>
</div>
<?php
$opcionesPath = __DIR__ . '/../plugins/clips/opciones.php';
if (is_file($opcionesPath)) {
    require $opcionesPath;
} else {
    echo '<div class="card" style="padding:20px"><p>Plugin Audio Clips no encontrado.</p></div>';
}
