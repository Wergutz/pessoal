<?php
require __DIR__ . '/inc/lib.php';
require __DIR__ . '/inc/layout.php';

exigir_login();

/** Campos ocultos que reproduzem o que foi enviado (para reenviar após conflito). */
function campos_ocultos(array $dados, string $prefixo = ''): string
{
    $h = '';
    foreach ($dados as $k => $v) {
        $nome = $prefixo === '' ? (string)$k : $prefixo . '[' . $k . ']';
        if (is_array($v)) $h .= campos_ocultos($v, $nome);
        else $h .= '<input type="hidden" name="' . e($nome) . '" value="' . e((string)$v) . '">';
    }
    return $h;
}

/** Outra pessoa salvou o mesmo jogo enquanto você editava: mostra as duas versões e deixa escolher. */
function tela_conflito(array $atual): void
{
    $db = db();
    foreach ($db['jogos'] as $x) if ($x['id'] === $atual['id']) $atual = $x; // com casa/fora resolvidos
    $p = $_POST;
    $p['versao'] = versao_jogo($atual);
    $fmt = fn($gc, $gf) => ($gc === null || $gc === '') ? 'sem placar' : $gc . ' x ' . $gf;
    topo('Conflito de edição', 'painel');
    ?>
    <section class="card">
      <h2>⚠️ Este jogo foi alterado por outra pessoa</h2>
      <p><strong><?= e(rotulo_jogo($atual)) ?> · <?= e(nome_time($db, $atual['casa'])) ?> x <?= e(nome_time($db, $atual['fora'])) ?></strong> foi salvo
        por <strong><?= e($atual['alterado_por'] ?? 'outra pessoa') ?></strong><?= !empty($atual['alterado_em']) ? ' às ' . e($atual['alterado_em']) : '' ?> enquanto você editava.
        <strong>Os seus dados ainda NÃO foram salvos.</strong></p>
      <div class="grade-2">
        <div class="card"><h3>Já salvo pelo outro</h3><p class="placar-grande"><?= e($fmt($atual['gc'], $atual['gf'])) ?></p>
          <p class="muted pequeno"><?= $atual['encerrado'] ? 'Encerrado' : (!empty($atual['andamento']) ? 'Em andamento' : 'Pendente') ?></p></div>
        <div class="card"><h3>O que você digitou</h3><p class="placar-grande"><?= e($fmt($_POST['gc'] ?? '', $_POST['gf'] ?? '')) ?></p>
          <p class="muted pequeno"><?= !empty($_POST['andamento']) ? 'Em andamento' : (($_POST['gc'] ?? '') !== '' ? 'Encerrado' : 'Sem placar') ?></p></div>
      </div>
      <div class="acoes" style="margin-top:14px">
        <form method="post" action="painel.php"><?= campos_ocultos($p) ?><button class="btn">Salvar os MEUS dados por cima</button></form>
        <a class="btn btn-sec" href="painel.php?aba=jogo&id=<?= e($atual['id']) ?>">Descartar os meus e abrir o jogo atualizado</a>
      </div>
      <p class="muted pequeno">Combine com o outro coordenador antes de sobrescrever. A versão anterior sempre fica guardada na aba Backups.</p>
    </section>
    <?php
    rodape();
}
$u = usuario();
$coord = eh_coord();
$aba = $_GET['aba'] ?? ($coord ? 'jogos' : 'inicio');

// ============================================================
// AÇÕES (POST)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $acao = $_POST['acao'] ?? '';
    $volta = $_POST['volta'] ?? 'painel.php';
    if (!preg_match('/^painel\.php(\?[\w=&%.-]*)?$/', $volta)) $volta = 'painel.php';

    try {
        switch ($acao) {
            // ---------------- Trocar a própria senha ----------------
            case 'senha':
                $db = db_load();
                $hash = $coord ? $db['coord']['senha_hash'] : $db['times'][$u]['senha_hash'];
                $nova = (string)($_POST['nova'] ?? '');
                if (!password_verify((string)($_POST['atual'] ?? ''), $hash)) throw new RuntimeException('Senha atual incorreta.');
                if (mb_strlen($nova) < 6) throw new RuntimeException('A nova senha precisa ter pelo menos 6 caracteres.');
                if ($nova !== ($_POST['confirma'] ?? '')) throw new RuntimeException('A confirmação não confere.');
                db_update(function (&$db) use ($coord, $u, $nova) {
                    $h = password_hash($nova, PASSWORD_DEFAULT);
                    if ($coord) $db['coord']['senha_hash'] = $h; else $db['times'][$u]['senha_hash'] = $h;
                });
                flash('Senha alterada com sucesso.');
                break;

            // ---------------- Elenco ----------------
            case 'elenco':
                $tid = $coord ? ($_POST['time'] ?? '') : $u;
                $db = db_load();
                if (!isset($db['times'][$tid])) throw new RuntimeException('Equipe inválida.');
                if (!$coord && !empty($db['elenco_bloqueado'])) throw new RuntimeException('A coordenação bloqueou a edição dos elencos.');
                db_update(function (&$db) use ($tid) {
                    $lista = [];
                    foreach ($_POST['jog'] ?? [] as $pid => $p) {
                        if (!empty($p['remover']) || trim($p['nome'] ?? '') === '') continue;
                        $lista[] = ['id' => (string)$pid, 'nome' => mb_substr(trim($p['nome']), 0, 60),
                            'numero' => mb_substr(trim($p['numero'] ?? ''), 0, 3), 'posicao' => mb_substr(trim($p['posicao'] ?? ''), 0, 20)];
                    }
                    // manter apenas IDs que já eram deste time
                    $validos = array_column($db['times'][$tid]['jogadores'], 'id');
                    $lista = array_values(array_filter($lista, fn($p) => in_array($p['id'], $validos, true)));
                    // novos: um por linha -> "10 - Nome - Posição" ou "Nome"
                    foreach (preg_split('/\R/', (string)($_POST['novos'] ?? '')) as $linha) {
                        $linha = trim($linha);
                        if ($linha === '') continue;
                        $partes = array_map('trim', preg_split('/\s*[-;|\t]\s*/', $linha));
                        $num = '';
                        if (preg_match('/^\d{1,3}$/', $partes[0]) && count($partes) > 1) $num = array_shift($partes);
                        elseif (preg_match('/^(\d{1,3})\s+(.+)$/', $partes[0], $m)) { $num = $m[1]; $partes[0] = $m[2]; }
                        $lista[] = ['id' => 'p' . ($db['seq']++), 'nome' => mb_substr($partes[0], 0, 60),
                            'numero' => $num, 'posicao' => mb_substr($partes[1] ?? '', 0, 20)];
                    }
                    $vistos = [];
                    foreach ($lista as $p) {
                        if ($p['numero'] !== '' && !preg_match('/^\d{1,3}$/', $p['numero'])) throw new RuntimeException('Camisa inválida para ' . $p['nome'] . ': use somente números.');
                        if ($p['numero'] === '') continue;
                        if (isset($vistos[$p['numero']])) throw new RuntimeException('Camisa ' . $p['numero'] . ' repetida: ' . $vistos[$p['numero']] . ' e ' . $p['nome'] . '.');
                        $vistos[$p['numero']] = $p['nome'];
                    }
                    $db['times'][$tid]['jogadores'] = $lista;
                });
                flash('Elenco salvo.');
                break;

            // ---------------- Resultado / agenda de jogo ----------------
            case 'jogo':
                if (!$coord) throw new RuntimeException('Sem permissão.');
                $id = $_POST['id'] ?? '';
                $dbv = db();
                $jogo = null;
                foreach ($dbv['jogos'] as $j) if ($j['id'] === $id) $jogo = $j;
                if (!$jogo) throw new RuntimeException('Jogo não encontrado.');
                $vForm = (string)($_POST['versao'] ?? '');
                if ($vForm !== '' && $vForm !== versao_jogo($jogo)) throw new Conflito($jogo);

                $num = fn($k) => ($_POST[$k] ?? '') === '' ? null : max(0, (int)$_POST[$k]);
                $gc = $num('gc'); $gf = $num('gf'); $pc = $num('pc'); $pf = $num('pf');
                // Placar preenchido = jogo encerrado (conta na tabela), a não ser que esteja marcado "em andamento".
                $andamento = !empty($_POST['andamento']);
                if (($gc === null) !== ($gf === null)) throw new RuntimeException('Preencha o placar dos dois times.');
                if ($gc !== null && ($jogo['casa'] === null || $jogo['fora'] === null)) throw new RuntimeException('Os participantes deste jogo ainda não estão definidos.');
                $enc = $gc !== null && !$andamento;
                if ($enc) {
                    if ($jogo['fase'] !== 'grupo' && $gc === $gf && ($pc === null || $pf === null || $pc === $pf))
                        throw new RuntimeException('Jogo eliminatório empatado: informe o placar dos pênaltis (com vencedor).');
                }
                if ($jogo['fase'] === 'grupo' || $gc !== $gf) { $pc = $pf = null; }

                // gols por jogador
                $gols = [];
                $soma = [$jogo['casa'] => 0, $jogo['fora'] => 0];
                foreach (array_filter([$jogo['casa'], $jogo['fora']]) as $tid) {
                    foreach ($dbv['times'][$tid]['jogadores'] as $p) {
                        $q = (int)($_POST['gol'][$p['id']] ?? 0);
                        if ($q > 0) { $gols[$p['id']] = $q; $soma[$tid] += $q; }
                    }
                }
                if ($jogo['casa'] && $soma[$jogo['casa']] > (int)$gc) throw new RuntimeException('Há mais gols marcados por jogadores do mandante do que no placar.');
                if ($jogo['fora'] && $soma[$jogo['fora']] > (int)$gf) throw new RuntimeException('Há mais gols marcados por jogadores do visitante do que no placar.');

                // cartões por jogador (amarelos 0–2, vermelho 0–1)
                $cartoes = [];
                foreach (array_filter([$jogo['casa'], $jogo['fora']]) as $tid) {
                    foreach ($dbv['times'][$tid]['jogadores'] as $p) {
                        $a = min(2, max(0, (int)($_POST['ca'][$p['id']] ?? 0)));
                        $v = !empty($_POST['cv'][$p['id']]) ? 1 : 0;
                        if ($a || $v) $cartoes[$p['id']] = ['a' => $a, 'v' => $v];
                    }
                }
                // faltas por time em cada tempo
                $faltas = [];
                foreach (['casa', 'fora'] as $lado) {
                    foreach ([1, 2] as $tempo) {
                        // até 5 faltas em caixinhas; da 6ª em diante cada falta é um shootout
                        $caixas = min(5, count((array)($_POST['faltas'][$lado][$tempo] ?? [])));
                        $so = min(50, max(0, (int)($_POST['shootouts'][$lado][$tempo] ?? 0)));
                        if ($so > 0) $caixas = 5; // shootout só existe depois da 5ª falta
                        $faltas[$lado][$tempo] = $caixas + $so;
                    }
                }
                // goleiro de cada time neste jogo
                $goleiros = [];
                foreach (['casa', 'fora'] as $lado) {
                    $tid = $jogo[$lado];
                    $gid = (string)($_POST['goleiro'][$lado] ?? '');
                    if ($tid && $gid !== '' && in_array($gid, array_column($dbv['times'][$tid]['jogadores'], 'id'), true)) $goleiros[$lado] = $gid;
                }

                db_update(function (&$db) use ($id, $gc, $gf, $pc, $pf, $enc, $gols, $cartoes, $faltas, $goleiros) {
                    foreach ($db['jogos'] as &$j) {
                        if ($j['id'] !== $id) continue;
                        $vForm = (string)($_POST['versao'] ?? '');
                        if ($vForm !== '' && $vForm !== versao_jogo($j)) throw new Conflito($j);
                        $j['alterado_por'] = quem_sou();
                        $j['alterado_em'] = date('d/m H:i:s');
                        $j['data']  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['data'] ?? '') ? $_POST['data'] : '';
                        $j['hora']  = preg_match('/^\d{2}:\d{2}$/', $_POST['hora'] ?? '') ? $_POST['hora'] : '';
                        $j['local'] = mb_substr(trim($_POST['local'] ?? ''), 0, 80);
                        $j['quadra'] = in_array($_POST['quadra'] ?? '', ['1', '2'], true) ? $_POST['quadra'] : '';
                        $j['obs']   = mb_substr(trim($_POST['obs'] ?? ''), 0, 200);
                        $j['gc'] = $gc; $j['gf'] = $gf; $j['pc'] = $pc; $j['pf'] = $pf;
                        $j['encerrado'] = $enc;
                        $j['andamento'] = !$enc && $gc !== null;
                        $j['gols'] = $gols;
                        $j['cartoes'] = $cartoes;
                        $j['faltas'] = $faltas;
                        $j['goleiros'] = $goleiros;
                    }
                });
                $falta = $enc && $jogo['casa'] && ((empty($goleiros['casa']) && goleiro_padrao($dbv, $jogo['casa']) === '') || (empty($goleiros['fora']) && goleiro_padrao($dbv, $jogo['fora']) === ''));
                $msg = 'Jogo ' . $id . ' salvo';
                if ($enc) $msg .= ': resultado final ' . $gc . ' x ' . $gf . ' — já conta na classificação.';
                elseif ($gc !== null) $msg .= ': placar parcial ' . $gc . ' x ' . $gf . ' (em andamento, ainda não conta na classificação).';
                else $msg .= ' (sem placar).';
                flash($msg . ($falta ? ' Atenção: informe o goleiro dos dois times (conta para o troféu de goleiro menos vazado).' : ''), $falta ? 'erro' : 'ok');
                $volta = 'painel.php?aba=jogos';
                break;

            // ---------------- Dados da equipe (coordenação) ----------------
            case 'time':
                if (!$coord) throw new RuntimeException('Sem permissão.');
                $tid = $_POST['time'] ?? '';
                $db = db_load();
                if (!isset($db['times'][$tid])) throw new RuntimeException('Equipe inválida.');
                $arquivo = salvar_imagem('escudo', $tid);
                $novaSenha = (string)($_POST['nova_senha'] ?? '');
                if ($novaSenha !== '' && mb_strlen($novaSenha) < 6) throw new RuntimeException('A senha da equipe precisa ter pelo menos 6 caracteres.');
                db_update(function (&$db) use ($tid, $arquivo, $novaSenha) {
                    $t = &$db['times'][$tid];
                    $nome = trim($_POST['nome'] ?? '');
                    if ($nome !== '') $t['nome'] = mb_substr($nome, 0, 40);
                    $sigla = trim($_POST['sigla'] ?? '');
                    if ($sigla !== '') $t['sigla'] = mb_strtoupper(mb_substr($sigla, 0, 4));
                    $t['cor1'] = cor_valida($_POST['cor1'] ?? '', $t['cor1']);
                    $t['cor2'] = cor_valida($_POST['cor2'] ?? '', $t['cor2']);
                    $antigo = $t['escudo'];
                    if ($arquivo) $t['escudo'] = $arquivo;
                    elseif (!empty($_POST['remover_escudo'])) $t['escudo'] = '';
                    if ($antigo && $antigo !== $t['escudo']) apagar_upload($antigo);
                    if ($novaSenha !== '') $t['senha_hash'] = password_hash($novaSenha, PASSWORD_DEFAULT);
                });
                flash('Equipe atualizada.');
                break;

            // ---------------- Configurações gerais ----------------
            case 'config':
                if (!$coord) throw new RuntimeException('Sem permissão.');
                $logo = salvar_imagem('logo', 'logo');
                db_update(function (&$db) use ($logo) {
                    $antigo = $db['logo'] ?? '';
                    if ($logo) $db['logo'] = $logo;
                    elseif (!empty($_POST['remover_logo'])) $db['logo'] = '';
                    if ($antigo && $antigo !== ($db['logo'] ?? '')) apagar_upload($antigo);
                    $n = trim($_POST['nome'] ?? '');
                    if ($n !== '') $db['nome'] = mb_substr($n, 0, 60);
                    $db['elenco_bloqueado'] = !empty($_POST['elenco_bloqueado']);
                });
                flash('Configurações salvas.');
                break;

            case 'restaurar':
                if (!$coord) throw new RuntimeException('Sem permissão.');
                $nome = basename((string)($_POST['arquivo'] ?? ''));
                $arq = BACKUP_DIR . '/' . $nome;
                if (!preg_match('/^db-[\d-]+\.json$/', $nome) || !in_array($arq, backups(), true)) throw new RuntimeException('Backup não encontrado.');
                $dados = db_ler_arquivo($arq);
                if (!$dados) throw new RuntimeException('Este backup está danificado e não pode ser restaurado.');
                db_update(function (&$db) use ($dados) { $db = $dados; }); // a versão atual vira backup antes
                flash('Versão de ' . descrever_backup($arq) . ' restaurada. A versão que estava em uso foi guardada nos backups.');
                $volta = 'painel.php?aba=backup';
                break;

            case 'reiniciar':
                if (!$coord) throw new RuntimeException('Sem permissão.');
                if (array_filter(db()['jogos'], fn($j) => $j['encerrado'] || $j['gc'] !== null)) throw new RuntimeException('Bloqueado: já existem resultados lançados. Para voltar a uma versão anterior, use a aba Backups.');
                if (($_POST['confirmar'] ?? '') !== 'REINICIAR') throw new RuntimeException('Digite REINICIAR para confirmar.');
                db_update(function (&$db) {
                    $db['jogos'] = gerar_tabela(array_keys($db['times']));
                });
                flash('Tabela reiniciada: todos os resultados foram apagados.');
                break;
        }
        $quem = quem_sou();
        $det = match ($acao) {
            'jogo'  => 'jogo ' . ($_POST['id'] ?? '') . ': placar ' . ($_POST['gc'] ?? '') . ' x ' . ($_POST['gf'] ?? '') . (!empty($_POST['andamento']) ? ' (em andamento)' : ''),
            'elenco', 'time' => $acao . ' ' . ($_POST['time'] ?? $u),
            'restaurar' => 'restaurou backup ' . ($_POST['arquivo'] ?? ''),
            default => $acao,
        };
        registrar($quem, $det);
    } catch (Conflito $c) {
        tela_conflito($c->atual);
        exit;
    } catch (RuntimeException $ex) {
        flash($ex->getMessage(), 'erro');
    }
    redirect($volta);
}

// ============================================================
// TELAS
// ============================================================
$db = db();
// download de backup / dados atuais (somente coordenação)
if ($coord && $aba === 'backup' && isset($_GET['baixar'])) {
    $b = basename((string)$_GET['baixar']);
    $arq = $b === 'atual' ? DB_FILE : BACKUP_DIR . '/' . $b;
    if ($b !== 'atual' && !in_array($arq, backups(), true)) redirect('painel.php?aba=backup');
    $tr = db_trava(LOCK_SH);
    $conteudo = (string)file_get_contents($arq);
    db_destravar($tr);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="copa-do-rei-' . ($b === 'atual' ? date('Ymd-His') : preg_replace('/^db-|\.json$/', '', $b)) . '.json"');
    echo $conteudo;
    exit;
}

$abas = $coord
    ? ['jogos' => 'Jogos e resultados', 'equipes' => 'Equipes', 'backup' => 'Backups', 'config' => 'Configurações', 'senha' => 'Minha senha']
    : ['inicio' => 'Meus jogos', 'elenco' => 'Elenco e camisas', 'senha' => 'Minha senha'];

topo('Painel', 'painel');
$senhaPadrao = $coord ? password_verify(cfg()['senha_coordenacao'], $db['coord']['senha_hash'])
                      : password_verify(cfg()['times'][$u]['senha'] ?? '', $db['times'][$u]['senha_hash']);
$timesPadrao = $coord ? array_keys(array_filter($db['times'], fn($t, $tid) => password_verify(cfg()['times'][$tid]['senha'] ?? '', $t['senha_hash']), ARRAY_FILTER_USE_BOTH)) : [];
?>
<?php if ($senhaPadrao): ?>
  <div class="aviso aviso-erro">⚠️ <strong>Você está usando a senha inicial</strong>, que é pública (está no GitHub). Qualquer pessoa pode entrar e alterar os dados. <a href="painel.php?aba=senha">Troque agora →</a></div>
<?php endif; ?>
<?php if ($timesPadrao): ?>
  <div class="aviso">🔑 Equipes ainda com a senha inicial: <?= e(nomes_times($db, $timesPadrao)) ?>. Elas só editam o próprio elenco, mas é bom trocar em <a href="painel.php?aba=equipes">Equipes</a>.</div>
<?php endif; ?>
<section class="painel-topo">
  <?php if ($coord): ?>
    <h1>🛡️ Coordenação</h1>
  <?php else: $t = $db['times'][$u]; ?>
    <div class="hero-time mini" style="--c1:<?= e($t['cor1']) ?>;--c2:<?= e($t['cor2']) ?>">
      <?= escudo($db, $u, 'lg') ?><div><small>Painel da equipe</small><h1><?= e($t['nome']) ?></h1></div>
    </div>
  <?php endif; ?>
  <nav class="abas">
    <?php foreach ($abas as $k => $txt): ?>
      <a href="painel.php?aba=<?= $k ?>" class="<?= $aba === $k || ($aba === 'jogo' && $k === 'jogos') || ($aba === 'elenco' && $k === 'equipes' && $coord) ? 'ativo' : '' ?>"><?= $txt ?></a>
    <?php endforeach; ?>
  </nav>
</section>

<?php
// ------------------------------------------------------------
// Tela: minha senha
// ------------------------------------------------------------
if ($aba === 'senha'): ?>
  <section class="card estreito">
    <h2>Alterar senha</h2>
    <form method="post">
      <?= csrf_campo() ?><input type="hidden" name="acao" value="senha"><input type="hidden" name="volta" value="painel.php?aba=senha">
      <label>Senha atual <input type="password" name="atual" required autocomplete="current-password"></label>
      <label>Nova senha <input type="password" name="nova" required minlength="6" autocomplete="new-password"></label>
      <label>Confirmar nova senha <input type="password" name="confirma" required minlength="6" autocomplete="new-password"></label>
      <button class="btn">Salvar</button>
    </form>
  </section>

<?php
// ------------------------------------------------------------
// Tela: elenco (time edita o seu; coordenação edita qualquer um)
// ------------------------------------------------------------
elseif ($aba === 'elenco'):
    $tid = $coord ? ($_GET['time'] ?? '') : $u;
    if (!isset($db['times'][$tid])) { echo '<p>Equipe inválida.</p>'; rodape(); exit; }
    $t = $db['times'][$tid];
    $bloq = !$coord && !empty($db['elenco_bloqueado']);
    $voltaEl = 'painel.php?aba=elenco' . ($coord ? '&time=' . $tid : '');
?>
  <section class="card">
    <h2>Elenco — <?= e($t['nome']) ?> <span class="muted">(<?= count($t['jogadores']) ?> jogadores)</span></h2>
    <?php if ($bloq): ?><div class="aviso aviso-erro">A edição de elencos está bloqueada pela coordenação.</div>
    <?php else: ?><p class="muted pequeno">Para mudar o número da camisa, altere a coluna <strong>Camisa</strong> e clique em <strong>Salvar</strong>. O número aparece no site e na súmula do mesário. Não pode repetir número no mesmo time.</p><?php endif; ?>
    <form method="post">
      <?= csrf_campo() ?><input type="hidden" name="acao" value="elenco"><input type="hidden" name="time" value="<?= e($tid) ?>"><input type="hidden" name="volta" value="<?= e($voltaEl) ?>">
      <?php if ($t['jogadores']): ?>
      <div class="tabela-wrap">
      <table class="tabela form-tabela">
        <thead><tr><th>Camisa</th><th class="esq">Nome</th><th class="esq col-pos">Posição</th><th>Remover</th></tr></thead>
        <tbody>
        <?php foreach ($t['jogadores'] as $p): $pid = e($p['id']); ?>
          <tr>
            <td><input class="in-num in-camisa" name="jog[<?= $pid ?>][numero]" value="<?= e($p['numero']) ?>" maxlength="3" inputmode="numeric" pattern="[0-9]{0,3}" title="Somente números" <?= $bloq ? 'disabled' : '' ?>></td>
            <td><input name="jog[<?= $pid ?>][nome]" value="<?= e($p['nome']) ?>" maxlength="60" <?= $bloq ? 'disabled' : '' ?>></td>
            <td class="col-pos"><input name="jog[<?= $pid ?>][posicao]" value="<?= e($p['posicao']) ?>" maxlength="20" list="posicoes" <?= $bloq ? 'disabled' : '' ?>></td>
            <td><input type="checkbox" name="jog[<?= $pid ?>][remover]" value="1" <?= $bloq ? 'disabled' : '' ?>></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php endif; ?>
      <?php if (!$bloq): ?>
        <label>Adicionar jogadores (um por linha — <code>número - nome - posição</code>, ou só o nome)
          <textarea name="novos" rows="6" placeholder="10 - João Silva - Meia&#10;1 - Carlos - Goleiro&#10;Pedro Souza"></textarea>
        </label>
        <button class="btn">Salvar elenco e camisas</button>
      <?php endif; ?>
      <datalist id="posicoes"><option>Goleiro</option><option>Zagueiro</option><option>Lateral</option><option>Volante</option><option>Meia</option><option>Atacante</option></datalist>
    </form>
  </section>
  <?php if ($coord): ?><a class="mais" href="painel.php?aba=equipes">← Voltar às equipes</a><?php endif; ?>

<?php
// ------------------------------------------------------------
// Tela: início do time
// ------------------------------------------------------------
elseif ($aba === 'inicio' && !$coord):
    $cl = classificacao($db);
    foreach ($cl as $i => $l) if ($l['id'] === $u) { $pos = $i + 1; $linha = $l; }
?>
  <?php $semNum = count(array_filter($db['times'][$u]['jogadores'], fn($p) => ($p['numero'] ?? '') === '')); ?>
  <div class="aviso">👕 Confira os números das camisas do seu elenco<?= $semNum ? " — <strong>$semNum jogador(es) sem número</strong>" : '' ?>. <a href="painel.php?aba=elenco">Editar elenco e camisas →</a></div>
  <div class="stats">
    <div><strong><?= $pos ?>º</strong><span>Posição</span></div>
    <div><strong><?= $linha['P'] ?></strong><span>Pontos</span></div>
    <div><strong><?= $linha['V'] ?>-<?= $linha['E'] ?>-<?= $linha['D'] ?></strong><span>V-E-D</span></div>
    <div><strong><?= $linha['SG'] ?></strong><span>Saldo</span></div>
  </div>
  <section class="card">
    <h2>Jogos da equipe</h2>
    <?php foreach ($db['jogos'] as $j) if (in_array($u, [$j['casa'], $j['fora']], true)) card_jogo($db, $j, $u); ?>
    <?php if ($pos > 3 && fase_grupos_encerrada($db)): ?><p class="muted">A equipe não se classificou para a fase final.</p><?php endif; ?>
  </section>

<?php
// ------------------------------------------------------------
// Tela: lista de jogos (coordenação)
// ------------------------------------------------------------
elseif ($aba === 'jogos' && $coord): ?>
  <script>setTimeout(function () { location.reload(); }, 60000); // atualiza a lista a cada 1 min (dois coordenadores)</script>
  <section class="card">
    <h2>Jogos e resultados</h2>
    <p class="muted pequeno">Clique em um jogo para lançar data, local, placar e goleadores. Semifinal e Final são preenchidas automaticamente ao fim da fase de classificação.</p>
    <div class="filtros imprimir">
      <span class="muted pequeno">🖨️ Imprimir súmulas:</span>
      <?php foreach (array_unique(array_filter(array_column($db['jogos'], 'rodada'))) as $r): ?>
        <a class="chip" href="sumula.php?rodada=<?= $r ?>" target="_blank">Rodada <?= $r ?></a>
      <?php endforeach; ?>
      <a class="chip" href="sumula.php?rodada=final" target="_blank">Semi + Final</a>
      <a class="chip" href="sumula.php?rodada=todos" target="_blank">Todas</a>
    </div>
    <div class="tabela-wrap">
    <table class="tabela lista-jogos">
      <thead><tr><th>Jogo</th><th class="esq">Fase</th><th>Quadra</th><th class="esq">Data</th><th class="dir">Mandante</th><th>Placar</th><th class="esq">Visitante</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($db['jogos'] as $j): ?>
        <tr>
          <td><?= e($j['id']) ?></td>
          <td class="esq"><?= e(nome_fase($j)) ?></td>
          <td><?= e($j['quadra'] ?? '') ?: '—' ?></td>
          <td class="esq"><?= data_br($j['data']) ?> <?= e($j['hora']) ?></td>
          <td class="dir"><?= e(nome_time($db, $j['casa'], rotulo_vaga($j, 'casa'))) ?></td>
          <td class="nowrap"><?= placar($j) ?></td>
          <td class="esq"><?= e(nome_time($db, $j['fora'], rotulo_vaga($j, 'fora'))) ?></td>
          <td><?= $j['encerrado'] ? '<span class="tag tag-ok">Encerrado</span>' : (!empty($j['andamento']) ? '<span class="tag tag-vivo">Em andamento</span>' : '<span class="tag">Pendente</span>') ?></td>
          <td class="nowrap"><a class="btn btn-sm" href="painel.php?aba=jogo&id=<?= e($j['id']) ?>">Editar</a> <a class="btn btn-sm btn-sec" href="sumula.php?id=<?= e($j['id']) ?>" target="_blank" title="Imprimir súmula">🖨️ Súmula</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </section>

<?php
// ------------------------------------------------------------
// Tela: editar um jogo (coordenação)
// ------------------------------------------------------------
elseif ($aba === 'jogo' && $coord):
    $j = null;
    foreach ($db['jogos'] as $x) if ($x['id'] === ($_GET['id'] ?? '')) $j = $x;
    if (!$j) { echo '<p>Jogo não encontrado.</p>'; rodape(); exit; }
    $definido = $j['casa'] !== null && $j['fora'] !== null;
    $mata = $j['fase'] !== 'grupo';
?>
  <section class="card">
    <h2><?= e($j['id']) ?> · <?= e(nome_fase($j)) ?></h2>
    <?php if (!empty($j['alterado_em'])): ?><p class="muted pequeno">Última alteração: <strong><?= e($j['alterado_por'] ?? '') ?></strong> às <?= e($j['alterado_em']) ?></p><?php endif; ?>
    <h3 class="confronto"><?= escudo($db, $j['casa']) ?> <?= e(nome_time($db, $j['casa'], rotulo_vaga($j, 'casa'))) ?> <span class="vs">x</span> <?= e(nome_time($db, $j['fora'], rotulo_vaga($j, 'fora'))) ?> <?= escudo($db, $j['fora']) ?></h3>
    <?php if (!$definido): ?><div class="aviso">Os participantes serão definidos automaticamente. Você já pode cadastrar data e local.</div><?php endif; ?>
    <form method="post">
      <?= csrf_campo() ?><input type="hidden" name="acao" value="jogo"><input type="hidden" name="versao" value="<?= e(versao_jogo($j)) ?>"><input type="hidden" name="id" value="<?= e($j['id']) ?>"><input type="hidden" name="volta" value="painel.php?aba=jogo&id=<?= e($j['id']) ?>">
      <div class="linha-form">
        <label>Data <input type="date" name="data" value="<?= e($j['data']) ?>"></label>
        <label>Hora <input type="time" name="hora" value="<?= e($j['hora']) ?>"></label>
        <label>Quadra <select name="quadra"><option value="">—</option><?php foreach (['1', '2'] as $q): ?><option value="<?= $q ?>" <?= ($j['quadra'] ?? '') === $q ? 'selected' : '' ?>>Quadra <?= $q ?></option><?php endforeach; ?></select></label>
        <label class="flex2">Local <input name="local" value="<?= e($j['local']) ?>" maxlength="80"></label>
      </div>
      <?php if ($definido): ?>
        <div class="linha-form placar-form">
          <label><?= e($db['times'][$j['casa']]['sigla']) ?> <input type="number" min="0" name="gc" value="<?= e((string)$j['gc']) ?>"></label>
          <span class="vs">x</span>
          <label><?= e($db['times'][$j['fora']]['sigla']) ?> <input type="number" min="0" name="gf" value="<?= e((string)$j['gf']) ?>"></label>
        </div>
        <?php if ($mata): ?>
          <div class="linha-form placar-form">
            <label>Pênaltis <?= e($db['times'][$j['casa']]['sigla']) ?> <input type="number" min="0" name="pc" value="<?= e((string)$j['pc']) ?>"></label>
            <span class="vs">x</span>
            <label>Pênaltis <?= e($db['times'][$j['fora']]['sigla']) ?> <input type="number" min="0" name="pf" value="<?= e((string)$j['pf']) ?>"></label>
          </div>
          <p class="muted pequeno">Pênaltis só são considerados se o jogo terminar empatado.</p>
        <?php endif; ?>

        <h3>Faltas por tempo</h3>
        <p class="muted pequeno">Marque uma caixa para cada falta (até 5). A partir da 6ª falta, cada falta é um shootout: informe a quantidade.</p>
        <div class="faltas-form">
          <?php foreach (['casa', 'fora'] as $lado): $tid = $j[$lado]; ?>
            <div>
              <h4><?= escudo($db, $tid, 'xs') ?> <?= e($db['times'][$tid]['nome']) ?></h4>
              <?php foreach ([1, 2] as $tempo): $fv = (int)($j['faltas'][$lado][$tempo] ?? 0); ?>
                <div class="faltas-tempo">
                  <span class="ft-label"><?= $tempo ?>º tempo</span>
                  <span class="ft-caixas">
                    <?php for ($n = 1; $n <= 5; $n++): ?>
                      <label class="ft-caixa"><input type="checkbox" name="faltas[<?= $lado ?>][<?= $tempo ?>][]" value="<?= $n ?>" <?= $n <= $fv ? 'checked' : '' ?>><span><?= $n ?></span></label>
                    <?php endfor; ?>
                  </span>
                  <label class="ft-so">Shootouts <input type="number" min="0" max="50" name="shootouts[<?= $lado ?>][<?= $tempo ?>]" value="<?= max(0, $fv - 5) ?: '' ?>" placeholder="0"></label>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endforeach; ?>
        </div>

        <h3>🧤 Goleiros</h3>
        <div class="faltas-form">
          <?php foreach (['casa', 'fora'] as $lado): $tid = $j[$lado]; $sel = $j['goleiros'][$lado] ?? goleiro_sugerido($db, $tid, $j['id']); ?>
            <label><?= escudo($db, $tid, 'xs') ?> Goleiro — <?= e($db['times'][$tid]['nome']) ?>
              <select name="goleiro[<?= $lado ?>]">
                <option value="">— selecionar —</option>
                <?php foreach ($db['times'][$tid]['jogadores'] as $p): ?>
                  <option value="<?= e($p['id']) ?>" <?= $sel === $p['id'] ? 'selected' : '' ?>><?= ($p['numero'] ?? '') !== '' ? e($p['numero']) . ' · ' : '' ?><?= e($p['nome']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
          <?php endforeach; ?>
        </div>
        <p class="muted pequeno">O goleiro é sempre o <strong>camisa 1</strong> de cada time (já vem marcado). Só troque se outro jogador foi para o gol neste jogo. Conta para o troféu de goleiro menos vazado.</p>

        <h3>Gols e cartões</h3>
        <div class="grade-2">
          <?php foreach ([$j['casa'], $j['fora']] as $tid): $t = $db['times'][$tid]; ?>
            <div>
              <h4><?= escudo($db, $tid, 'xs') ?> <?= e($t['nome']) ?></h4>
              <?php if (!$t['jogadores']): ?>
                <p class="muted pequeno">Elenco não cadastrado.</p>
              <?php else: ?>
                <table class="tabela form-tabela sumula-tab">
                  <thead><tr><th class="esq">Jogador</th><th>Gols</th><th title="Cartões amarelos">🟨</th><th title="Cartão vermelho">🟥</th></tr></thead>
                  <tbody>
                  <?php foreach ($t['jogadores'] as $p): $pid = e($p['id']); $c = $j['cartoes'][$p['id']] ?? ['a' => 0, 'v' => 0]; ?>
                    <tr>
                      <td class="esq"><?= ($p['numero'] ?? '') !== '' ? e($p['numero']) . ' · ' : '' ?><?= e($p['nome']) ?></td>
                      <td><input class="in-num" type="number" min="0" max="20" name="gol[<?= $pid ?>]" value="<?= (int)($j['gols'][$p['id']] ?? 0) ?: '' ?>" placeholder="0"></td>
                      <td><select class="in-num" name="ca[<?= $pid ?>]"><option value="0">–</option><option value="1" <?= $c['a'] == 1 ? 'selected' : '' ?>>1</option><option value="2" <?= $c['a'] == 2 ? 'selected' : '' ?>>2</option></select></td>
                      <td><input type="checkbox" name="cv[<?= $pid ?>]" value="1" <?= $c['v'] ? 'checked' : '' ?>></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <p class="muted pequeno">Gols contra podem ser deixados sem jogador.</p>
      <?php endif; ?>
      <label>Observação <input name="obs" value="<?= e($j['obs']) ?>" maxlength="200" placeholder="Ex.: W.O., jogo adiado..."></label>
      <?php if ($definido): ?>
        <label class="check"><input type="checkbox" name="andamento" value="1" <?= !empty($j['andamento']) ? 'checked' : '' ?>> Jogo em andamento — placar parcial (ainda não conta na classificação)</label>
        <p class="muted pequeno">Com o placar preenchido e esta caixa desmarcada, o jogo é encerrado e já entra na classificação. Para "desencerrar", apague o placar ou marque em andamento.</p>
      <?php endif; ?>
      <script>
        // marcar a caixa N marca de 1 até N; clicar na última marcada desmarca ela
        document.querySelectorAll('.ft-caixas').forEach(function (grupo) {
          var cx = grupo.querySelectorAll('input');
          cx.forEach(function (c, i) {
            c.addEventListener('click', function () {
              var ultima = 0; cx.forEach(function (o, k) { if (o !== c && o.checked) ultima = k + 1; });
              var alvo = (!c.checked && ultima <= i) ? i : i + 1;
              if (!c.checked && ultima > i) alvo = i + 1;
              cx.forEach(function (o, k) { o.checked = k < alvo; });
            });
          });
        });
      </script>
      <div class="acoes"><button class="btn">Salvar</button> <a href="sumula.php?id=<?= e($j['id']) ?>" target="_blank">🖨️ Imprimir súmula</a> <a href="painel.php?aba=jogos">Cancelar</a></div>
    </form>
  </section>

<?php
// ------------------------------------------------------------
// Tela: equipes (coordenação)
// ------------------------------------------------------------
elseif ($aba === 'equipes' && $coord): ?>
  <div class="grade-2">
  <?php foreach ($db['times'] as $tid => $t): ?>
    <section class="card">
      <h2><?= escudo($db, $tid, 'sm') ?> <?= e($t['nome']) ?></h2>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_campo() ?><input type="hidden" name="acao" value="time"><input type="hidden" name="time" value="<?= e($tid) ?>"><input type="hidden" name="volta" value="painel.php?aba=equipes">
        <div class="linha-form">
          <label class="flex2">Nome <input name="nome" value="<?= e($t['nome']) ?>" maxlength="40" required></label>
          <label>Sigla <input name="sigla" value="<?= e($t['sigla']) ?>" maxlength="4" required></label>
        </div>
        <div class="linha-form">
          <label>Cor principal <input type="color" name="cor1" value="<?= e($t['cor1']) ?>"></label>
          <label>Cor secundária <input type="color" name="cor2" value="<?= e($t['cor2']) ?>"></label>
        </div>
        <label>Escudo (PNG/JPG/WEBP, até 2 MB) <input type="file" name="escudo" accept="image/png,image/jpeg,image/webp,image/gif"></label>
        <?php if ($t['escudo']): ?><label class="check"><input type="checkbox" name="remover_escudo" value="1"> Remover escudo atual</label><?php endif; ?>
        <label>Nova senha da equipe <span class="muted">(deixe vazio para manter)</span> <input type="text" name="nova_senha" minlength="6" autocomplete="off"></label>
        <div class="acoes"><button class="btn">Salvar</button> <a href="painel.php?aba=elenco&time=<?= e($tid) ?>">Elenco (<?= count($t['jogadores']) ?>) →</a></div>
      </form>
    </section>
  <?php endforeach; ?>
  </div>

<?php
// ------------------------------------------------------------
// Tela: configurações (coordenação)
// ------------------------------------------------------------
elseif ($aba === 'config' && $coord): ?>
  <section class="card estreito">
    <h2>Configurações</h2>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_campo() ?><input type="hidden" name="acao" value="config"><input type="hidden" name="volta" value="painel.php?aba=config">
      <?php if ($lg = logo_url($db)): ?><img class="logo-prev" src="<?= e($lg) ?>" alt="Logo atual"><?php endif; ?>
      <label>Logo oficial do campeonato (PNG, JPG ou WEBP, até 3 MB) <input type="file" name="logo" accept="image/png,image/jpeg,image/webp,image/gif"></label>
      <?php if (!empty($db['logo'])): ?><label class="check"><input type="checkbox" name="remover_logo" value="1"> Remover logo enviado</label><?php endif; ?>
      <label>Nome do campeonato <input name="nome" value="<?= e($db['nome']) ?>" maxlength="60"></label>
      <label class="check"><input type="checkbox" name="elenco_bloqueado" value="1" <?= !empty($db['elenco_bloqueado']) ? 'checked' : '' ?>> Bloquear edição de elencos pelas equipes</label>
      <button class="btn">Salvar</button>
    </form>
  </section>
  <section class="card estreito perigo">
    <h2>Reiniciar tabela</h2>
    <p>Gera a tabela de jogos novamente e <strong>apaga todos os resultados</strong>. Equipes e elencos são mantidos.</p>
    <form method="post">
      <?= csrf_campo() ?><input type="hidden" name="acao" value="reiniciar"><input type="hidden" name="volta" value="painel.php?aba=config">
      <label>Digite <code>REINICIAR</code> para confirmar <input name="confirmar" autocomplete="off"></label>
      <button class="btn btn-perigo">Reiniciar</button>
    </form>
  </section>

<?php
// ------------------------------------------------------------
// Tela: backups (coordenação)
// ------------------------------------------------------------
elseif ($aba === 'backup' && $coord):
    $lista = backups();
    $log = is_file(LOG_FILE) ? array_slice(array_reverse(file(LOG_FILE, FILE_IGNORE_NEW_LINES)), 0, 60) : [];
?>
  <section class="card">
    <h2>💾 Backups</h2>
    <p>Cada alteração salva vira uma versão guardada no servidor (até <?= BACKUP_MAX ?> versões; a primeira da lista é igual aos dados atuais). Se algo der errado, restaure uma versão anterior — restaurar também cria uma versão nova, então nada se perde.</p>
    <p><a class="btn" href="painel.php?aba=backup&baixar=atual">⬇️ Baixar dados atuais</a> <span class="muted pequeno">Guarde uma cópia no celular/computador de tempos em tempos.</span></p>
  </section>
  <section class="card">
    <h2>Versões anteriores <span class="muted">(<?= count($lista) ?>)</span></h2>
    <?php if (!$lista): ?>
      <p class="muted">Ainda não há backups — o primeiro é criado na próxima alteração salva.</p>
    <?php else: ?>
      <div class="tabela-wrap">
      <table class="tabela compacta">
        <thead><tr><th class="esq">Salvo em</th><th>Jogos encerrados</th><th></th></tr></thead>
        <tbody>
        <?php foreach (array_slice($lista, 0, 40) as $b): $d = db_ler_arquivo($b); $nome = basename($b); ?>
          <tr>
            <td class="esq"><?= e(descrever_backup($b)) ?></td>
            <td><?= $d ? count(array_filter($d['jogos'], fn($j) => $j['encerrado'])) : '<span class="tag">danificado</span>' ?></td>
            <td class="nowrap">
              <a class="btn btn-sm btn-sec" href="painel.php?aba=backup&baixar=<?= e($nome) ?>">Baixar</a>
              <?php if ($d): ?>
              <form method="post" style="display:inline" onsubmit="return confirm('Restaurar a versão de <?= e(descrever_backup($b)) ?>? A versão atual será guardada como backup.')">
                <?= csrf_campo() ?><input type="hidden" name="acao" value="restaurar"><input type="hidden" name="arquivo" value="<?= e($nome) ?>"><input type="hidden" name="volta" value="painel.php?aba=backup">
                <button class="btn btn-sm">Restaurar</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    <?php endif; ?>
  </section>
  <section class="card">
    <h2>📝 Histórico de alterações</h2>
    <?php if (!$log): ?><p class="muted">Nenhuma alteração registrada ainda.</p><?php else: ?>
      <pre class="historico"><?= e(implode("\n", $log)) ?></pre>
    <?php endif; ?>
  </section>

<?php else: redirect('painel.php'); endif; ?>

<?php rodape(); ?>
