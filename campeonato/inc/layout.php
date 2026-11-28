<?php
declare(strict_types=1);

function topo(string $titulo, string $ativo = ''): void
{
    $db = db();
    $u = usuario();
    $links = [
        'index'  => ['index.php', 'Classificação'],
        'jogos'  => ['jogos.php', 'Jogos'],
        'artilharia' => ['artilharia.php', 'Artilharia'],
        'times'  => ['times.php', 'Equipes'],
    ];
    ?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($titulo) ?> · <?= e($db['nome']) ?></title>
<link rel="stylesheet" href="assets/style.css?v=19">
</head>
<body>
<header class="topo">
  <div class="topo-in">
    <a class="marca" href="index.php"><?php if ($lg = logo_url($db)): ?><img src="<?= e($lg) ?>" alt=""><?php else: ?>⚽<?php endif; ?> <span><?= e($db['nome']) ?></span></a>
    <nav>
      <?php foreach ($links as $k => [$href, $txt]): ?>
        <a href="<?= $href ?>" class="<?= $ativo === $k ? 'ativo' : '' ?>"><?= $txt ?></a>
      <?php endforeach; ?>
      <?php if ($u === null): ?>
        <a href="login.php" class="btn-login <?= $ativo === 'login' ? 'ativo' : '' ?>">Entrar</a>
      <?php else: ?>
        <a href="painel.php" class="btn-login <?= $ativo === 'painel' ? 'ativo' : '' ?>">
          <?= $u === 'coord' ? 'Coordenação' : e($db['times'][$u]['sigla'] ?? 'Painel') ?>
        </a>
        <a href="logout.php">Sair</a>
      <?php endif; ?>
    </nav>
  </div>
</header>
<main class="conteudo">
<?php
    if ($f = flash()) {
        echo '<div class="aviso aviso-' . e($f[1]) . '">' . e($f[0]) . '</div>';
    }
}

function rodape(): void
{
    ?>
</main>
<footer class="rodape">Sistema todos contra todos · 1º vai direto à final · 2º x 3º disputam a outra vaga</footer>
</body>
</html>
<?php
}

function card_jogo(array $db, array $j, ?string $destaque = null): void
{
    $cls = 'jogo' . ($j['encerrado'] ? ' encerrado' : '') . ($j['fase'] !== 'grupo' ? ' mata' : '');
    $res = '';
    if ($destaque && $j['encerrado'] && in_array($destaque, [$j['casa'], $j['fora']], true)) {
        $meu = $j['casa'] === $destaque ? $j['gc'] : $j['gf'];
        $dele = $j['casa'] === $destaque ? $j['gf'] : $j['gc'];
        $v = vencedor($j);
        $res = $v === $destaque ? 'V' : ($v === null && $meu === $dele ? 'E' : 'D');
    }
    ?>
    <div class="<?= $cls ?>">
      <div class="jogo-info">
        <span class="fase"><?= e(rotulo_jogo($j)) ?> · <?= e(nome_fase($j)) ?></span>
        <?php if ($j['data'] || $j['hora']): ?>
          <span><?= data_br($j['data']) ?> <?= e($j['hora']) ?></span>
        <?php else: ?>
          <span class="muted">Data a definir</span>
        <?php endif; ?>
        <?php if (!empty($j['quadra'])): ?><span class="quadra">Quadra <?= e($j['quadra']) ?></span><?php endif; ?>
        <?php if ($j['local']): ?><span class="muted">📍 <?= e($j['local']) ?></span><?php endif; ?>
        <?php if ($res): ?><span class="forma forma-<?= $res ?>"><?= $res ?></span><?php endif; ?>
      </div>
      <div class="jogo-linha">
        <a class="lado casa" href="<?= $j['casa'] ? 'time.php?id=' . e($j['casa']) : '#' ?>">
          <span class="tnome"><?= e(nome_time($db, $j['casa'], rotulo_vaga($j, 'casa'))) ?></span>
          <?= escudo($db, $j['casa']) ?>
        </a>
        <div class="placar"><?= placar($j) ?></div>
        <a class="lado fora" href="<?= $j['fora'] ? 'time.php?id=' . e($j['fora']) : '#' ?>">
          <?= escudo($db, $j['fora']) ?>
          <span class="tnome"><?= e(nome_time($db, $j['fora'], rotulo_vaga($j, 'fora'))) ?></span>
        </a>
      </div>
      <?php if (($j['encerrado'] || !empty($j['andamento'])) && $j['gols']): ?>
        <div class="goleadores"><?= lista_gols($db, $j) ?></div>
      <?php endif; ?>
      <?php if ($j['casa'] && $j['fora'] && !empty($j['cartoes'])): ?>
        <div class="cartoes"><?= lista_cartoes($db, $j) ?></div>
      <?php endif; ?>
      <?php if ($j['casa'] && $j['fora'] && ($ft = texto_faltas($j))): ?>
        <div class="faltas-linha"><?= $ft ?></div>
      <?php endif; ?>
      <?php if ($j['obs']): ?><div class="obs"><?= e($j['obs']) ?></div><?php endif; ?>
    </div>
    <?php
}

function lista_gols(array $db, array $j): string
{
    $porTime = [$j['casa'] => [], $j['fora'] => []];
    foreach ([$j['casa'], $j['fora']] as $tid) {
        if ($tid === null) continue;
        foreach ($db['times'][$tid]['jogadores'] as $p) {
            $q = (int)($j['gols'][$p['id']] ?? 0);
            if ($q > 0) {
                $porTime[$tid][] = nome_jogador($p) . ($q > 1 ? " ($q)" : '');
            }
        }
    }
    $c = $porTime[$j['casa']] ?? [];
    $f = $porTime[$j['fora']] ?? [];
    return '<span>' . ($c ? '⚽ ' . implode(', ', $c) : '') . '</span>'
         . '<span>' . ($f ? implode(', ', $f) . ' ⚽' : '') . '</span>';
}

function lista_cartoes(array $db, array $j): string
{
    $out = [];
    foreach (['casa', 'fora'] as $lado) {
        $itens = [];
        foreach ($db['times'][$j[$lado]]['jogadores'] as $p) {
            $c = $j['cartoes'][$p['id']] ?? null;
            if (!$c) continue;
            $ic = str_repeat('<i class="cartao cartao-a"></i>', (int)$c['a']) . ($c['v'] ? '<i class="cartao cartao-v"></i>' : '');
            $itens[] = $ic . nome_jogador($p);
        }
        $out[] = '<span>' . implode(', ', $itens) . '</span>';
    }
    return implode('', $out);
}

/** Ex.: "3 + 2 = 5 | Faltas | 4 + 1 = 5" (vazio se nada foi lançado). */
function texto_faltas(array $j): string
{
    $f = $j['faltas'] ?? [];
    $tem = false;
    $lados = [];
    foreach (['casa', 'fora'] as $lado) {
        $t1 = $f[$lado][1] ?? null;
        $t2 = $f[$lado][2] ?? null;
        if ((int)$t1 > 0 || (int)$t2 > 0) $tem = true;
        $so = max(0, (int)$t1 - 5) + max(0, (int)$t2 - 5);
        $lados[$lado] = '<b>' . (int)$t1 . '</b> + <b>' . (int)$t2 . '</b> = <b>' . ((int)$t1 + (int)$t2) . '</b>'
            . ($so ? ' <span class="so">' . $so . ' shootout' . ($so > 1 ? 's' : '') . '</span>' : '');
    }
    if (!$tem) return '';
    return '<span>' . $lados['casa'] . '</span><span>Faltas (1º + 2º)</span><span>' . $lados['fora'] . '</span>';
}
