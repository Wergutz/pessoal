<?php
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/layout.php';

$db = db();
$filtro = $_GET['time'] ?? '';
if ($filtro !== '' && !isset($db['times'][$filtro])) $filtro = '';
$todos = artilharia($db);

// posição com empate (mesmo número de gols = mesma posição)
$pos = 0; $ant = null;
foreach ($todos as $i => &$p) {
    if ($p['gols'] !== $ant) { $pos = $i + 1; $ant = $p['gols']; }
    $p['pos'] = $pos;
}
unset($p);
$lista = $filtro ? array_values(array_filter($todos, fn($p) => $p['time'] === $filtro)) : $todos;
$totalGols = array_sum(array_column($lista, 'gols'));
$temVivo = (bool)array_filter($lista, fn($p) => $p['vivo'] > 0);

topo('Artilharia', 'artilharia');
?>
<section class="card">
  <h2>⚽ Artilharia</h2>
  <div class="filtros">
    <a href="artilharia.php" class="chip <?= $filtro === '' ? 'ativo' : '' ?>">Todos</a>
    <?php foreach ($db['times'] as $tid => $t): ?>
      <a href="artilharia.php?time=<?= e($tid) ?>" class="chip <?= $filtro === $tid ? 'ativo' : '' ?>"><?= escudo($db, $tid, 'xs') ?> <span class="chip-nome"><?= e($t['nome']) ?></span></a>
    <?php endforeach; ?>
  </div>
</section>

<section class="card">
  <?php if (!$lista): ?>
    <p class="muted">Nenhum gol registrado<?= $filtro ? ' para esta equipe' : '' ?> ainda.</p>
  <?php else: ?>
    <p class="muted pequeno"><?= count($lista) ?> goleador<?= count($lista) == 1 ? '' : 'es' ?> · <?= $totalGols ?> gol<?= $totalGols == 1 ? '' : 's' ?> com autor<?= $temVivo ? ' · <span class="ao-vivo">inclui jogo em andamento</span>' : '' ?></p>
    <div class="tabela-wrap">
    <table class="tabela artilharia">
      <thead><tr><th>#</th><th class="esq">Jogador</th><th class="esq ocultar-mob">Equipe</th><th title="Jogos com gol">Jogos</th><th>Gols</th></tr></thead>
      <tbody>
      <?php foreach ($lista as $p): $t = $db['times'][$p['time']]; ?>
        <tr class="<?= $p['pos'] === 1 ? 'lider' : '' ?>">
          <td><span class="pos"><?= $p['pos'] ?></span></td>
          <td class="esq"><?= escudo($db, $p['time'], 'sm') ?> <?= nome_jogador($p) ?> <span class="muted so-mob">· <?= e($t['sigla']) ?></span></td>
          <td class="esq ocultar-mob"><a class="time-link" href="time.php?id=<?= e($p['time']) ?>"><?= e($t['nome']) ?></a></td>
          <td><?= $p['jogos'] ?></td>
          <td class="gols-col"><strong><?= $p['gols'] ?></strong><?= $p['vivo'] ? ' <span class="ao-vivo">+' . $p['vivo'] . ' ao vivo</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p class="muted pequeno">Gols contra não entram na artilharia.</p>
  <?php endif; ?>
</section>
<?php rodape(); ?>
