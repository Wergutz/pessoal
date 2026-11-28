<?php
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/layout.php';

$db = db();
$tid = $_GET['id'] ?? '';
if (!isset($db['times'][$tid])) {
    redirect('times.php');
}
$t = $db['times'][$tid];
$cl = classificacao($db);
$pos = 0;
$linha = null;
foreach ($cl as $i => $l) {
    if ($l['id'] === $tid) { $pos = $i + 1; $linha = $l; }
}
$jogos = array_filter($db['jogos'], fn($j) => in_array($tid, [$j['casa'], $j['fora']], true));

// gols por jogador
$gols = [];
foreach ($db['jogos'] as $j) {
    if (!$j['encerrado']) continue;
    foreach ($j['gols'] as $pid => $q) $gols[$pid] = ($gols[$pid] ?? 0) + (int)$q;
}
// cartões e faltas (contam também jogos ainda não encerrados, se lançados)
$ca = $cv = [];
$faltasTime = 0;
foreach ($db['jogos'] as $j) {
    foreach ($j['cartoes'] ?? [] as $pid => $c) {
        $ca[$pid] = ($ca[$pid] ?? 0) + (int)$c['a'];
        $cv[$pid] = ($cv[$pid] ?? 0) + (int)$c['v'];
    }
    foreach (['casa', 'fora'] as $lado) {
        if ($j[$lado] === $tid) $faltasTime += (int)($j['faltas'][$lado][1] ?? 0) + (int)($j['faltas'][$lado][2] ?? 0);
    }
}
$jogadores = $t['jogadores'];
usort($jogadores, fn($a, $b) => (int)($a['numero'] ?: 999) <=> (int)($b['numero'] ?: 999)); // estável: sem número mantém a ordem

$temPos = (bool)array_filter(array_column($jogadores, 'posicao'));

topo($t['nome'], 'times');
?>
<nav class="nav-times">
  <a class="voltar" href="times.php">← Todas as equipes</a>
  <div class="filtros">
    <?php foreach ($db['times'] as $oid => $o): ?>
      <a href="time.php?id=<?= e($oid) ?>" class="chip <?= $oid === $tid ? 'ativo' : '' ?>" title="<?= e($o['nome']) ?>"><?= escudo($db, $oid, 'xs') ?> <span class="chip-nome"><?= e($o['nome']) ?></span></a>
    <?php endforeach; ?>
  </div>
</nav>
<section class="hero-time" style="--c1:<?= e($t['cor1']) ?>;--c2:<?= e($t['cor2']) ?>">
  <?= escudo($db, $tid, 'xl') ?>
  <div>
    <h1><?= e($t['nome']) ?></h1>
    <p><?= $pos ?>º lugar · <?= $linha['P'] ?> pts · <?= $linha['V'] ?>V <?= $linha['E'] ?>E <?= $linha['D'] ?>D · SG <?= $linha['SG'] ?> · <?= $faltasTime ?> faltas</p>
  </div>
</section>

<div class="grade-2">
  <section class="card">
    <h2>Jogos da equipe <a class="btn btn-sm btn-sec imprimir-btn" href="imprimir.php?time=<?= e($tid) ?>" target="_blank">🖨️ Imprimir</a></h2>
    <?php foreach ($jogos as $j) card_jogo($db, $j, $tid); ?>
    <?php if (!$jogos): ?><p class="muted">Nenhum jogo.</p><?php endif; ?>
  </section>

  <section class="card">
    <h2>Elenco</h2>
    <?php if (!$jogadores): ?>
      <p class="muted">Elenco ainda não cadastrado.</p>
    <?php else: ?>
      <table class="tabela compacta">
        <thead><tr><th>Nº</th><th class="esq">Jogador</th><?php if ($temPos): ?><th class="esq">Posição</th><?php endif; ?><th>Gols</th><th title="Cartões amarelos"><i class="cartao cartao-a"></i></th><th title="Cartões vermelhos"><i class="cartao cartao-v"></i></th></tr></thead>
        <tbody>
        <?php foreach ($jogadores as $p): ?>
          <tr>
            <td><?php if (($p['numero'] ?? '') !== ''): ?><span class="camisa" style="background:<?= e($t['cor1']) ?>;color:<?= e($t['cor2']) ?>"><?= e($p['numero']) ?></span><?php endif; ?></td>
            <td class="esq"><?= e($p['nome']) ?></td>
            <?php if ($temPos): ?><td class="esq muted"><?= e($p['posicao'] ?? '') ?></td><?php endif; ?>
            <td><?= $gols[$p['id']] ?? 0 ?></td>
            <td><?= $ca[$p['id']] ?? 0 ?></td>
            <td><?= $cv[$p['id']] ?? 0 ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>
</div>
<?php rodape(); ?>
