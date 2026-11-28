<?php
declare(strict_types=1);

date_default_timezone_set('America/Sao_Paulo');

// ------------------------------------------------------------
// Sessão
// ------------------------------------------------------------
if (session_status() !== PHP_SESSION_ACTIVE) {
    // sessão de 12 h em pasta própria (o login não cai no meio de um jogo)
    $dirSess = __DIR__ . '/../data/sessoes';
    if (!is_dir($dirSess)) @mkdir($dirSess, 0700, true);
    if (is_dir($dirSess) && is_writable($dirSess)) session_save_path($dirSess);
    ini_set('session.gc_maxlifetime', '43200');
    session_set_cookie_params([
        'lifetime' => 43200,
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_name('campeonato');
    session_start();
}

const DB_FILE = __DIR__ . '/../data/db.json';
const UPLOAD_DIR = __DIR__ . '/../uploads';

function cfg(): array
{
    static $c = null;
    return $c ??= require __DIR__ . '/../config.php';
}

// ------------------------------------------------------------
// Banco de dados (arquivo JSON) — gravação segura + backups
// ------------------------------------------------------------
const BACKUP_DIR  = __DIR__ . '/../data/backups';
const LOCK_FILE   = __DIR__ . '/../data/db.lock';
const LOG_FILE    = __DIR__ . '/../data/historico.log';
const BACKUP_MAX  = 500;   // versões guardadas no servidor

/** Trava global (compartilhada para leitura, exclusiva para escrita). */
function db_trava(int $modo)
{
    $dir = dirname(DB_FILE);
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $fp = fopen(LOCK_FILE, 'c');
    flock($fp, $modo);
    return $fp;
}

function db_destravar($fp): void
{
    flock($fp, LOCK_UN);
    fclose($fp);
}

/** Banco válido = array com equipes e jogos. */
function db_valido($db): bool
{
    return is_array($db) && !empty($db['times']) && is_array($db['times']) && !empty($db['jogos']) && is_array($db['jogos']);
}

function db_ler_arquivo(string $arq): ?array
{
    if (!is_file($arq)) return null;
    $db = json_decode((string)file_get_contents($arq), true);
    return db_valido($db) ? $db : null;
}

/** Lista de backups (mais recente primeiro). */
function backups(): array
{
    $l = glob(BACKUP_DIR . '/db-*.json') ?: [];
    rsort($l);
    return $l;
}

/** Último backup válido (para recuperar um banco perdido ou corrompido). */
function db_ultimo_backup(): ?array
{
    foreach (backups() as $b) {
        if ($db = db_ler_arquivo($b)) return $db;
    }
    return null;
}

function backup_nome(): string
{
    $t = microtime(true);
    do {
        $n = BACKUP_DIR . '/db-' . date('Ymd-His', (int)$t) . '-' . sprintf('%03d', (int)(($t - floor($t)) * 1000)) . '.json';
        $t += 0.001;
    } while (file_exists($n));
    return $n;
}

/** Grava de forma atômica: arquivo temporário + rename. Guarda a versão anterior como backup. */
function db_gravar(array $db): void
{
    if (!db_valido($db)) throw new RuntimeException('Gravação recusada: dados inválidos (nada foi alterado).');
    $json = json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) throw new RuntimeException('Gravação recusada: erro ao gerar os dados (nada foi alterado).');

    if (!is_dir(BACKUP_DIR)) mkdir(BACKUP_DIR, 0775, true);
    // primeira gravação com backups: guarda também a versão que já existia
    if (!backups() && is_file(DB_FILE) && db_ler_arquivo(DB_FILE)) @copy(DB_FILE, backup_nome());

    $tmp = DB_FILE . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $json) !== strlen($json)) {
        @unlink($tmp);
        throw new RuntimeException('Falha ao gravar no disco (nada foi alterado).');
    }
    if (function_exists('fsync')) { $h = fopen($tmp, 'r'); @fsync($h); fclose($h); }
    if (!rename($tmp, DB_FILE)) {
        @unlink($tmp);
        throw new RuntimeException('Falha ao gravar no disco (nada foi alterado).');
    }

    // cada versão gravada vira um backup (o mais recente é sempre igual aos dados atuais)
    @copy(DB_FILE, backup_nome());

    // mantém só as últimas BACKUP_MAX versões
    $todos = backups();
    foreach (array_slice($todos, BACKUP_MAX) as $velho) @unlink($velho);
}

function db_load(): array
{
    $tr = db_trava(LOCK_SH);
    $db = db_ler_arquivo(DB_FILE);
    db_destravar($tr);
    if ($db) return $db;

    // arquivo ausente ou corrompido: recupera do último backup; só cria do zero se não houver nenhum
    $tr = db_trava(LOCK_EX);
    $db = db_ler_arquivo(DB_FILE);
    if (!$db) {
        $existia = is_file(DB_FILE);
        if (!is_dir(BACKUP_DIR)) mkdir(BACKUP_DIR, 0775, true);
        if ($existia) @copy(DB_FILE, BACKUP_DIR . '/corrompido-' . date('Ymd-His') . '.json');
        $bk = db_ultimo_backup();
        $db = $bk ?? db_inicial();
        $tmp = DB_FILE . '.tmp-' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmp, DB_FILE);
        registrar('sistema', $bk ? 'ATENÇÃO: dados atuais ' . ($existia ? 'danificados' : 'ausentes') . ' — recuperados do último backup'
                                 : ($existia ? 'ATENÇÃO: dados danificados e sem backup — banco recriado' : 'banco criado'));
    }
    db_destravar($tr);
    return $db;
}

function db_save(array $db): void
{
    $tr = db_trava(LOCK_EX);
    try { db_gravar($db); } finally { db_destravar($tr); }
}

/** Lê, aplica $fn e grava — tudo sob trava exclusiva. Se algo falhar, nada é gravado. */
function db_update(callable $fn): void
{
    db_load(); // garante que o arquivo existe e é válido
    $tr = db_trava(LOCK_EX);
    try {
        $db = db_ler_arquivo(DB_FILE);
        if (!$db) throw new RuntimeException('Não foi possível ler os dados atuais (nada foi alterado). Tente de novo.');
        $fn($db);
        db_gravar($db);
    } finally {
        db_destravar($tr);
    }
}

/** "28/11/2026 15:42:10" a partir do nome do arquivo de backup. */
function descrever_backup(string $arq): string
{
    return preg_match('/db-(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})/', basename($arq), $m)
        ? "$m[3]/$m[2]/$m[1] $m[4]:$m[5]:$m[6]" : basename($arq);
}

/** Erro de edição simultânea: outra pessoa salvou o mesmo item enquanto você editava. */
class Conflito extends RuntimeException
{
    public function __construct(public array $atual, string $msg = 'Alterado por outra pessoa enquanto você editava.')
    {
        parent::__construct($msg);
    }
}

/** "Impressão digital" do jogo, para detectar edição simultânea (casa/fora da semi/final são calculados, ficam de fora). */
function versao_jogo(array $j): string
{
    unset($j['casa'], $j['fora']);
    return md5(json_encode($j));
}

/** Quem está logado, para o histórico: "Coordenação (Ana)" ou o nome da equipe. */
function quem_sou(): string
{
    $u = usuario();
    if ($u === 'coord') return 'Coordenação' . (!empty($_SESSION['nome']) ? ' (' . $_SESSION['nome'] . ')' : '');
    return db()['times'][$u]['nome'] ?? (string)$u;
}

/** Histórico de alterações (quem fez o quê e quando). */
function registrar(string $quem, string $oque): void
{
    $dir = dirname(LOG_FILE);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents(LOG_FILE, date('d/m/Y H:i:s') . ' | ' . $quem . ' | ' . str_replace(["\n", "\r"], ' ', $oque) . "\n", FILE_APPEND | LOCK_EX);
}

function db_inicial(): array
{
    $c = cfg();
    $times = [];
    foreach ($c['times'] as $id => $t) {
        $times[$id] = [
            'nome'       => $t['nome'],
            'sigla'      => $t['sigla'],
            'cor1'       => $t['cor1'],
            'cor2'       => $t['cor2'],
            'escudo'     => $t['escudo'] ?? '',
            'senha_hash' => password_hash($t['senha'], PASSWORD_DEFAULT),
            'jogadores'  => [],
        ];
    }
    return [
        'nome'  => $c['nome_campeonato'],
        'coord' => ['senha_hash' => password_hash($c['senha_coordenacao'], PASSWORD_DEFAULT)],
        'times' => $times,
        'jogos' => gerar_tabela(array_keys($times)),
        'seq'   => 1,
        'tabela_versao' => cfg()['tabela_versao'] ?? 1,
    ];
}

/**
 * Todos contra todos (método do círculo). Com 5 equipes:
 * 5 rodadas, 2 jogos por rodada, 1 equipe folga em cada rodada.
 * Depois: Semifinal (2º x 3º) e Final (1º x vencedor da semi).
 */
function gerar_tabela(array $ids): array
{
    // tabela oficial definida no config.php
    if (!empty(cfg()['tabela'])) {
        $jogos = [];
        $num = 1;
        foreach (cfg()['tabela'] as [$rodada, $quadra, $casa, $fora]) {
            $j = novo_jogo('J' . $num++, 'grupo', (int)$rodada, $casa, $fora);
            $j['quadra'] = (string)$quadra;
            $j['data'] = cfg()['data_jogos'] ?? '';
            $jogos[] = $j;
        }
        foreach (['semi', 'final'] as $fase) {
            $j = novo_jogo('J' . $num++, $fase, null, null, null);
            $j['data'] = cfg()['data_jogos'] ?? '';
            $jogos[] = $j;
        }
        return $jogos;
    }
    // sem tabela oficial: todos contra todos pelo método do círculo
    $lista = $ids;
    if (count($lista) % 2) {
        $lista[] = null; // folga
    }
    $n = count($lista);
    $jogos = [];
    $num = 1;
    for ($r = 0; $r < $n - 1; $r++) {
        for ($i = 0; $i < $n / 2; $i++) {
            $a = $lista[$i];
            $b = $lista[$n - 1 - $i];
            if ($a === null || $b === null) {
                continue;
            }
            // alterna mando para equilibrar
            if (($r + $i) % 2) {
                [$a, $b] = [$b, $a];
            }
            $jogos[] = novo_jogo('J' . $num++, 'grupo', $r + 1, $a, $b);
        }
        // rotaciona mantendo o primeiro fixo
        $fixo = array_shift($lista);
        $ult = array_pop($lista);
        array_unshift($lista, $ult);
        array_unshift($lista, $fixo);
    }
    $jogos[] = novo_jogo('SEMI', 'semi', null, null, null);
    $jogos[] = novo_jogo('FINAL', 'final', null, null, null);
    return $jogos;
}

function novo_jogo(string $id, string $fase, ?int $rodada, ?string $casa, ?string $fora): array
{
    return [
        'id' => $id, 'fase' => $fase, 'rodada' => $rodada,
        'casa' => $casa, 'fora' => $fora,
        'data' => '', 'hora' => '', 'local' => '', 'quadra' => '',
        'gc' => null, 'gf' => null,       // gols casa / fora
        'pc' => null, 'pf' => null,       // pênaltis (só mata-mata)
        'encerrado' => false,
        'gols' => [],                     // [jogador_id => qtd]
        'obs' => '',
    ];
}

// ------------------------------------------------------------
// Classificação
// ------------------------------------------------------------
function classificacao(array $db): array
{
    $c = cfg();
    $tab = [];
    foreach ($db['times'] as $id => $t) {
        $tab[$id] = ['id' => $id, 'J' => 0, 'V' => 0, 'E' => 0, 'D' => 0, 'GP' => 0, 'GC' => 0, 'SG' => 0, 'P' => 0, 'CA' => 0, 'forma' => []];
    }
    // jogador -> time (para somar cartões amarelos do time)
    $timeDe = [];
    foreach ($db['times'] as $id => $t) {
        foreach ($t['jogadores'] as $p) $timeDe[$p['id']] = $id;
    }
    foreach ($db['jogos'] as $j) {
        if ($j['fase'] !== 'grupo' || !$j['encerrado']) {
            continue;
        }
        $a = $j['casa'];
        $b = $j['fora'];
        $ga = (int)$j['gc'];
        $gb = (int)$j['gf'];
        foreach ($j['cartoes'] ?? [] as $pid => $ct) {
            if (isset($timeDe[$pid], $tab[$timeDe[$pid]])) $tab[$timeDe[$pid]]['CA'] += (int)$ct['a'];
        }
        foreach ([[$a, $ga, $gb, $b], [$b, $gb, $ga, $a]] as [$t, $pro, $contra, $adv]) {
            $tab[$t]['J']++;
            $tab[$t]['GP'] += $pro;
            $tab[$t]['GC'] += $contra;
            if ($pro > $contra) {
                $tab[$t]['V']++;
                $pts = $c['pontos_vitoria'];
                $tab[$t]['forma'][] = 'V';
            } elseif ($pro === $contra) {
                $tab[$t]['E']++;
                $pts = $c['pontos_empate'];
                $tab[$t]['forma'][] = 'E';
            } else {
                $tab[$t]['D']++;
                $pts = 0;
                $tab[$t]['forma'][] = 'D';
            }
            $tab[$t]['P'] += $pts;
        }
    }
    foreach ($tab as &$l) {
        $l['SG'] = $l['GP'] - $l['GC'];
    }
    unset($l);

    $nomes = array_map(fn($t) => $t['nome'], $db['times']);
    // Desempate (regulamento Copa do Rei): pontos, saldo de gols, gols marcados, menos cartões amarelos
    usort($tab, function ($x, $y) use ($nomes) {
        foreach (['P', 'SG', 'GP'] as $k) {
            if ($x[$k] !== $y[$k]) return $y[$k] <=> $x[$k];
        }
        if ($x['CA'] !== $y['CA']) return $x['CA'] <=> $y['CA'];
        return strcmp($nomes[$x['id']], $nomes[$y['id']]);
    });
    return $tab;
}

function fase_grupos_encerrada(array $db): bool
{
    foreach ($db['jogos'] as $j) {
        if ($j['fase'] === 'grupo' && !$j['encerrado']) {
            return false;
        }
    }
    return true;
}

function vencedor(array $j): ?string
{
    if (!$j['encerrado'] || $j['casa'] === null) {
        return null;
    }
    if ($j['gc'] > $j['gf']) return $j['casa'];
    if ($j['gf'] > $j['gc']) return $j['fora'];
    if ($j['pc'] !== null && $j['pf'] !== null && $j['pc'] !== $j['pf']) {
        return $j['pc'] > $j['pf'] ? $j['casa'] : $j['fora'];
    }
    return null;
}

/**
 * Preenche casa/fora da semi e da final a partir da classificação.
 * Só define os confrontos quando a fase de grupos termina.
 */
function resolver_mata_mata(array $db): array
{
    $ok = fase_grupos_encerrada($db);
    $cl = classificacao($db);
    $semiIdx = $finalIdx = null;
    foreach ($db['jogos'] as $i => $j) {
        if ($j['fase'] === 'semi') $semiIdx = $i;
        if ($j['fase'] === 'final') $finalIdx = $i;
    }
    if ($semiIdx !== null) {
        $db['jogos'][$semiIdx]['casa'] = $ok ? $cl[1]['id'] : null;
        $db['jogos'][$semiIdx]['fora'] = $ok ? $cl[2]['id'] : null;
    }
    if ($finalIdx !== null) {
        $db['jogos'][$finalIdx]['casa'] = $ok ? $cl[0]['id'] : null;
        $db['jogos'][$finalIdx]['fora'] = $semiIdx !== null ? vencedor($db['jogos'][$semiIdx]) : null;
    }
    return $db;
}

function rotulo_vaga(array $j, string $lado): string
{
    if ($j['fase'] === 'semi') return $lado === 'casa' ? '2º colocado' : '3º colocado';
    if ($j['fase'] === 'final') return $lado === 'casa' ? '1º colocado' : 'Vencedor da semifinal';
    return 'A definir';
}

/** "Jogo 4" a partir do id "J4". */
function rotulo_jogo(array $j): string
{
    return preg_match('/^J(\d+)$/', $j['id'], $m) ? 'Jogo ' . $m[1] : $j['id'];
}

function nome_fase(array $j): string
{
    return match ($j['fase']) {
        'semi'  => 'Semifinal',
        'final' => 'Final',
        default => 'Rodada ' . $j['rodada'],
    };
}

function artilharia(array $db): array
{
    $idx = [];
    foreach ($db['times'] as $tid => $t) {
        foreach ($t['jogadores'] as $p) {
            $idx[$p['id']] = ['id' => $p['id'], 'nome' => $p['nome'], 'numero' => $p['numero'] ?? '', 'time' => $tid, 'gols' => 0, 'jogos' => 0, 'vivo' => 0];
        }
    }
    foreach ($db['jogos'] as $j) {
        // conta jogos encerrados e também os em andamento (placar parcial)
        if (!$j['encerrado'] && empty($j['andamento'])) continue;
        foreach ($j['gols'] as $pid => $q) {
            if (!isset($idx[$pid]) || (int)$q <= 0) continue;
            $idx[$pid]['gols'] += (int)$q;
            $idx[$pid]['jogos']++;
            if (!$j['encerrado']) $idx[$pid]['vivo'] += (int)$q;
        }
    }
    $lista = array_values(array_filter($idx, fn($p) => $p['gols'] > 0));
    usort($lista, fn($a, $b) => [$b['gols'], $a['nome']] <=> [$a['gols'], $b['nome']]);
    return $lista;
}

/** Goleiro escolhido no jogo anterior do time (ou o jogador com posição "Goleiro"). */
/** Goleiro padrão do time: o camisa 1 (regra da Copa do Rei); se não houver, quem tiver posição "Goleiro". */
function goleiro_padrao(array $db, ?string $tid): string
{
    if ($tid === null || !isset($db['times'][$tid])) return '';
    foreach ($db['times'][$tid]['jogadores'] as $p) {
        if ((string)($p['numero'] ?? '') === '1') return $p['id'];
    }
    foreach ($db['times'][$tid]['jogadores'] as $p) {
        if (mb_strtolower($p['posicao'] ?? '') === 'goleiro') return $p['id'];
    }
    return '';
}

/** Mantido por compatibilidade: o goleiro sugerido é sempre o padrão (camisa 1). */
function goleiro_sugerido(array $db, ?string $tid, string $ateJogo): string
{
    return goleiro_padrao($db, $tid);
}

/**
 * Goleiro menos vazado. Concorrem só os goleiros que jogaram a Semifinal ou a Final;
 * vence quem sofreu menos gols no campeonato todo (pênaltis de desempate não contam).
 * Empate: mais jogos, depois nome.
 */
function goleiros(array $db): array
{
    $info = [];
    foreach ($db['times'] as $tid => $t) {
        foreach ($t['jogadores'] as $p) $info[$p['id']] = $p + ['time' => $tid];
    }
    $g = [];
    foreach ($db['jogos'] as $j) {
        if (!$j['encerrado'] || $j['casa'] === null || $j['fora'] === null) continue;
        foreach (['casa' => 'gf', 'fora' => 'gc'] as $lado => $contra) {
            $pid = $j['goleiros'][$lado] ?? '';
            if ($pid === '') $pid = goleiro_padrao($db, $j[$lado]); // sem goleiro marcado: camisa 1
            if ($pid === '' || !isset($info[$pid])) continue;
            $g[$pid] ??= ['id' => $pid, 'nome' => $info[$pid]['nome'], 'numero' => $info[$pid]['numero'] ?? '', 'time' => $info[$pid]['time'], 'J' => 0, 'GS' => 0, 'mata' => false];
            $g[$pid]['J']++;
            $g[$pid]['GS'] += (int)$j[$contra];
            if ($j['fase'] !== 'grupo') $g[$pid]['mata'] = true;
        }
    }
    $lista = array_values($g);
    usort($lista, fn($a, $b) => [$b['mata'], $a['GS'], $b['J'], $a['nome']] <=> [$a['mata'], $b['GS'], $a['J'], $b['nome']]);
    return $lista;
}

/** Vencedor do troféu de goleiro (só depois da Final encerrada). */
function goleiro_campeao(array $db): ?array
{
    if (campeao($db) === null) return null;
    foreach (goleiros($db) as $g) {
        if ($g['mata']) return $g;
    }
    return null;
}

function campeao(array $db): ?string
{
    foreach ($db['jogos'] as $j) {
        if ($j['fase'] === 'final') return vencedor($j);
    }
    return null;
}

/** Carrega o banco já com mata-mata resolvido (para exibição). */
function db(): array
{
    static $db = null;
    if ($db === null) {
        $db = db_load();
        if ((empty($db['elencos_importados']) || empty($db['camisas_importadas'])) && !empty(cfg()['elencos'])) {
            importar_elencos();
            $db = db_load();
        }
        $pendentes = array_diff(array_column(cfg()['correcoes'] ?? [], 'id'), $db['correcoes_aplicadas'] ?? []);
        if ($pendentes) {
            aplicar_correcoes();
            $db = db_load();
        }
        if (empty($db['placar_encerra'])) {
            db_update(function (&$db) {
                if (!empty($db['placar_encerra'])) return;
                foreach ($db['jogos'] as &$j) {
                    if (!$j['encerrado'] && empty($j['andamento']) && $j['gc'] !== null && $j['gf'] !== null && $j['casa'] !== null && $j['fora'] !== null) {
                        $empateMata = $j['fase'] !== 'grupo' && $j['gc'] === $j['gf'] && ($j['pc'] === null || $j['pc'] === $j['pf']);
                        if (!$empateMata) $j['encerrado'] = true;
                    }
                }
                unset($j);
                $db['placar_encerra'] = true;
            });
            $db = db_load();
        }
        if (($db['tabela_versao'] ?? 1) < (cfg()['tabela_versao'] ?? 1)) {
            migrar_tabela();
            $db = db_load();
        }
        $db = resolver_mata_mata($db);
    }
    return $db;
}

/** Aplica (uma vez cada) as correções de elenco do config.php: renomeia o jogador pelo número da camisa. */
function aplicar_correcoes(): void
{
    db_update(function (&$db) {
        $feitas = $db['correcoes_aplicadas'] ?? [];
        foreach (cfg()['correcoes'] ?? [] as $c) {
            if (in_array($c['id'], $feitas, true) || !isset($db['times'][$c['time']])) continue;
            $achou = false;
            foreach ($db['times'][$c['time']]['jogadores'] as &$p) {
                if ((string)($p['numero'] ?? '') === (string)$c['numero']) { $p['nome'] = $c['nome']; $achou = true; break; }
            }
            unset($p);
            if (!$achou) {
                $db['times'][$c['time']]['jogadores'][] = ['id' => 'p' . ($db['seq']++), 'nome' => $c['nome'], 'numero' => (string)$c['numero'], 'posicao' => ''];
            }
            $feitas[] = $c['id'];
        }
        $db['correcoes_aplicadas'] = $feitas;
    });
}

/**
 * Aplica a tabela oficial do config.php ao banco existente.
 * Dados já lançados (placar, gols, cartões, faltas, data, local...) são levados
 * para o novo jogo com o mesmo confronto; se o mando inverteu, os lados são trocados.
 */
function migrar_tabela(): void
{
    db_update(function (&$db) {
        $alvo = cfg()['tabela_versao'] ?? 1;
        if (($db['tabela_versao'] ?? 1) >= $alvo) return;
        $novos = gerar_tabela(array_keys($db['times']));
        $antigos = $db['jogos'];
        foreach ($novos as &$n) {
            foreach ($antigos as $k => $o) {
                $mesmo = $n['fase'] === 'grupo'
                    ? ($o['fase'] === 'grupo' && [$o['casa'], $o['fora']] == [$n['casa'], $n['fora']])
                    : $o['fase'] === $n['fase'];
                $inv = $n['fase'] === 'grupo' && $o['fase'] === 'grupo' && [$o['casa'], $o['fora']] == [$n['fora'], $n['casa']];
                if (!$mesmo && !$inv) continue;
                foreach (['hora', 'local', 'encerrado', 'gols', 'obs', 'cartoes', 'pc', 'pf'] as $c) {
                    if (array_key_exists($c, $o)) $n[$c] = $o[$c];
                }
                if (!empty($o['data'])) $n['data'] = $o['data'];
                if (!empty($o['quadra'])) $n['quadra'] = $o['quadra'];
                $n['gc'] = $inv ? $o['gf'] : $o['gc'];
                $n['gf'] = $inv ? $o['gc'] : $o['gf'];
                if ($inv) { $n['pc'] = $o['pf'] ?? null; $n['pf'] = $o['pc'] ?? null; }
                if (isset($o['goleiros'])) {
                    $n['goleiros'] = $inv ? array_filter(['casa' => $o['goleiros']['fora'] ?? null, 'fora' => $o['goleiros']['casa'] ?? null]) : $o['goleiros'];
                }
                if (isset($o['faltas'])) {
                    $n['faltas'] = $inv ? ['casa' => $o['faltas']['fora'] ?? [], 'fora' => $o['faltas']['casa'] ?? []] : $o['faltas'];
                }
                unset($antigos[$k]);
                break;
            }
        }
        unset($n);
        $db['jogos'] = $novos;
        $db['tabela_versao'] = $alvo;
    });
}

/** Importa (uma vez) os elencos do config.php para equipes ainda sem jogadores, e as camisas. */
function importar_elencos(): void
{
    db_update(function (&$db) {
        if (!empty($db['elencos_importados'])) return;
        foreach (cfg()['elencos'] as $tid => $nomes) {
            if (!isset($db['times'][$tid]) || $db['times'][$tid]['jogadores']) continue;
            foreach ($nomes as $i => $nome) {
                $db['times'][$tid]['jogadores'][] = ['id' => 'p' . ($db['seq']++), 'nome' => $nome, 'numero' => (string)($i + 1), 'posicao' => ''];
            }
        }
        $db['elencos_importados'] = true;
    });
    // camisas: o número da lista oficial é o número da camisa.
    // Preenche só jogadores (pelo nome) que ainda estão sem número.
    db_update(function (&$db) {
        if (!empty($db['camisas_importadas'])) return;
        foreach (cfg()['elencos'] as $tid => $nomes) {
            if (!isset($db['times'][$tid])) continue;
            $usados = array_filter(array_column($db['times'][$tid]['jogadores'], 'numero'), fn($n) => $n !== '');
            foreach ($db['times'][$tid]['jogadores'] as &$p) {
                $i = array_search($p['nome'], $nomes, true);
                $num = (string)($i + 1);
                if ($i !== false && ($p['numero'] ?? '') === '' && !in_array($num, $usados, true)) {
                    $p['numero'] = $num;
                    $usados[] = $num;
                }
            }
            unset($p);
        }
        $db['camisas_importadas'] = true;
    });
}

// ------------------------------------------------------------
// Autenticação
// ------------------------------------------------------------
function usuario(): ?string
{
    return $_SESSION['user'] ?? null; // 'coord' | id do time
}

function eh_coord(): bool
{
    return usuario() === 'coord';
}

function exigir_login(?string $papel = null): void
{
    $u = usuario();
    if ($u === null || ($papel === 'coord' && $u !== 'coord')) {
        header('Location: login.php');
        exit;
    }
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}

function csrf_campo(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

function csrf_check(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(400);
        die('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
          . '<body style="font-family:sans-serif;padding:24px;background:#111;color:#eee">'
          . '<h2>Sua sessão expirou</h2><p>Nada foi salvo. Toque em <b>Voltar</b> (os dados digitados continuam no formulário), '
          . '<a style="color:#f5c518" href="login.php" target="_blank">entre de novo numa nova aba</a> e depois salve outra vez.</p>'
          . '<p><button onclick="history.back()" style="padding:10px 18px;font-weight:bold">← Voltar</button></p></body>');
    }
}

function flash(?string $msg = null, string $tipo = 'ok'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = [$msg, $tipo];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

// ------------------------------------------------------------
// Utilidades de exibição
// ------------------------------------------------------------
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function cor_valida(string $c, string $padrao): string
{
    return preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? $c : $padrao;
}

function escudo(array $db, ?string $tid, string $tam = 'md'): string
{
    if ($tid === null || !isset($db['times'][$tid])) {
        return '<span class="escudo escudo-' . $tam . ' escudo-vazio">?</span>';
    }
    $t = $db['times'][$tid];
    if ($t['escudo'] !== '') {
        return '<img class="escudo escudo-' . $tam . '" src="' . e($t['escudo']) . '" alt="' . e($t['nome']) . '">';
    }
    return '<span class="escudo escudo-' . $tam . '" style="background:' . e($t['cor1']) . ';color:' . e($t['cor2']) . '">'
        . e(mb_substr($t['sigla'], 0, 3)) . '</span>';
}

/** Logo do campeonato: o enviado pelo painel ou o padrão em assets/. */
function logo_url(array $db, bool $impressao = false): string
{
    if (!empty($db['logo'])) return $db['logo'];
    // logo padrão: texto branco para o site (fundo preto), texto preto para impressão
    $arq = $impressao ? 'assets/logo-print.png' : 'assets/logo.png';
    return file_exists(__DIR__ . '/../' . $arq) ? $arq : '';
}

/** Salva uma imagem enviada em uploads/ e devolve o caminho relativo (ou null se nada foi enviado). */
function salvar_imagem(string $campo, string $prefixo): ?string
{
    if (empty($_FILES[$campo]['name'])) return null;
    if ($_FILES[$campo]['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Falha no envio da imagem.');
    if ($_FILES[$campo]['size'] > 3 * 1024 * 1024) throw new RuntimeException('Imagem muito grande (máx. 3 MB).');
    $info = @getimagesize($_FILES[$campo]['tmp_name']);
    $ext = match ($info['mime'] ?? '') { 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif', default => null };
    if (!$ext) throw new RuntimeException('Formato de imagem não aceito (use PNG, JPG, WEBP ou GIF).');
    if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0775, true);
    $arquivo = $prefixo . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$campo]['tmp_name'], UPLOAD_DIR . '/' . $arquivo)) throw new RuntimeException('Não foi possível salvar a imagem.');
    return 'uploads/' . $arquivo;
}

function apagar_upload(string $caminho): void
{
    if (str_starts_with($caminho, 'uploads/')) @unlink(UPLOAD_DIR . '/' . basename($caminho));
}

/** Nome do jogador com o número da camisa na frente, ex.: "10 · João Silva" (já escapado). */
function nome_jogador(array $p): string
{
    $n = (string)($p['numero'] ?? '');
    return ($n !== '' ? '<span class="num-camisa">' . e($n) . '</span> ' : '') . e($p['nome']);
}

/** Equipes que folgam em cada rodada: [rodada => [ids]]. */
function folgas(array $db): array
{
    $f = [];
    foreach ($db['jogos'] as $j) {
        if ($j['fase'] !== 'grupo') continue;
        $f[$j['rodada']] ??= array_keys($db['times']);
        $f[$j['rodada']] = array_values(array_diff($f[$j['rodada']], [$j['casa'], $j['fora']]));
    }
    return $f;
}

function nomes_times(array $db, array $ids): string
{
    return implode(', ', array_map(fn($i) => nome_time($db, $i), $ids));
}

function nome_time(array $db, ?string $tid, string $padrao = 'A definir'): string
{
    return $tid !== null && isset($db['times'][$tid]) ? $db['times'][$tid]['nome'] : $padrao;
}

function data_br(string $d): string
{
    if ($d === '') return '';
    $ts = strtotime($d);
    if (!$ts) return e($d);
    $dias = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
    return $dias[(int)date('w', $ts)] . ', ' . date('d/m', $ts);
}

function placar(array $j): string
{
    if (!$j['encerrado']) {
        if (!empty($j['andamento']) && $j['gc'] !== null) {
            return '<strong>' . (int)$j['gc'] . '</strong> <span class="vs">x</span> <strong>' . (int)$j['gf'] . '</strong><div class="ao-vivo">em andamento</div>';
        }
        return '<span class="vs">x</span>';
    }
    $s = '<strong>' . (int)$j['gc'] . '</strong> <span class="vs">x</span> <strong>' . (int)$j['gf'] . '</strong>';
    if ($j['pc'] !== null && $j['pf'] !== null && $j['fase'] !== 'grupo' && $j['gc'] === $j['gf']) {
        $s .= '<div class="penaltis">(' . (int)$j['pc'] . ' x ' . (int)$j['pf'] . ' pên.)</div>';
    }
    return $s;
}
