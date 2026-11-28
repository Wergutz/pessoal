<?php
// ============================================================
//  CONFIGURAÇÃO INICIAL DO CAMPEONATO
//  Estes valores só são usados na PRIMEIRA execução, para criar
//  o arquivo data/db.json. Depois disso, tudo é editado pelo
//  painel da Coordenação (nomes, cores, escudos, jogadores, senhas).
// ============================================================

return [
    'nome_campeonato' => 'Copa do Rei · Porto Alegre',

    // Senha inicial da coordenação (TROQUE no primeiro acesso!)
    'senha_coordenacao' => 'coord2026',

    // Pontuação
    'pontos_vitoria' => 3,
    'pontos_empate'  => 1,

    // Tabela oficial (Copa do Rei VIII — 28/11/2026). Ordem dos jogos:
    // [rodada, quadra, mandante, visitante]. Jogo 11 = Semifinal (2º x 3º), Jogo 12 = Final (1º x vencedor da semi).
    'data_jogos'     => '2026-11-28',
    'tabela_versao'  => 2,   // aumente para reaplicar a tabela abaixo no servidor (resultados lançados são mantidos)
    'tabela' => [
        [1, 1, 'redsocks', 'caes'],
        [1, 2, 'laranja',  'patricios'],
        [2, 1, 'redsocks', 'bitcoin'],
        [3, 1, 'caes',     'laranja'],
        [3, 2, 'bitcoin',  'patricios'],
        [4, 2, 'redsocks', 'laranja'],
        [5, 1, 'redsocks', 'patricios'],
        [5, 2, 'caes',     'bitcoin'],
        [6, 1, 'bitcoin',  'laranja'],
        [7, 1, 'caes',     'patricios'],
    ],

    // 5 equipes. Senha inicial de cada time
    // (TROQUE no primeiro acesso!)
    'times' => [
        'laranja'   => ['nome' => 'Laranja Mecânica', 'sigla' => 'LAR', 'cor1' => '#f07a1a', 'cor2' => '#111111', 'escudo' => 'assets/escudos/laranja.png',   'senha' => 'laranja2026'],
        'patricios' => ['nome' => 'Patrícios',        'sigla' => 'PAT', 'cor1' => '#2fa84f', 'cor2' => '#ffffff', 'escudo' => 'assets/escudos/patricios.png', 'senha' => 'patricios2026'],
        'caes'      => ['nome' => 'Cães de Guerra',   'sigla' => 'CDG', 'cor1' => '#111111', 'cor2' => '#ffffff', 'escudo' => 'assets/escudos/caes.png',      'senha' => 'caes2026'],
        'redsocks'  => ['nome' => 'Red Socks',        'sigla' => 'RED', 'cor1' => '#c8202f', 'cor2' => '#ffffff', 'escudo' => 'assets/escudos/redsocks.png',  'senha' => 'redsocks2026'],
        'bitcoin'   => ['nome' => 'Bitcoin',          'sigla' => 'BTC', 'cor1' => '#f2e600', 'cor2' => '#111111', 'escudo' => 'assets/escudos/bitcoin.png',   'senha' => 'bitcoin2026'],
    ],

    // Correções de elenco aplicadas uma única vez no servidor (cada uma com um id novo).
    // Troca o nome do jogador com aquele número de camisa no time.
    'correcoes' => [
        ['id' => 'c1', 'time' => 'redsocks', 'numero' => '9', 'nome' => 'Tafarel Rodrigues'],
        ['id' => 'c2', 'time' => 'caes', 'numero' => '6', 'nome' => 'Eduardo Lescano'],
    ],

    // Elencos oficiais (escalações da Copa do Rei VIII), na ordem da lista.
    // A posição na lista (1, 2, 3...) é o número da camisa.
    // São importados uma única vez para as equipes que ainda não têm jogadores cadastrados.
    'elencos' => [
        'laranja' => [
            'Henrique Bernardes Felizzola',
            'Raoni Ochoa',
            'Renato Sartori Krieger Monteiro',
            'Eduardo Lescano Soares',
            'Joseph Ribeiro Lopes',
            'Fábio André da Silva',
            'Tiago Ávila',
            'Luis Gustavo da Silva Garcia',
            'Gabriel von Wackerritt Guedes',
            'Guilherme Betanin',
            'Renan Teixeira Scapin',
        ],
        'patricios' => [
            'Nicolas Gabriel Bonifácio',
            'Luiz Gustavo Correa Jaques',
            'Ruy Araujo',
            'Gabriel Oestreich Koucher',
            'Eduardo Canquerini de Morais',
            'Guilherme Gonçalves Camargo',
            'Arthur Christoff Koucher',
            'Felipe Victorino da Silva',
            'Cayson Wesley Duarte da Silva',
            'Gustavo Cramer',
        ],
        'caes' => [
            'Junior Rampelotto',
            'Guilherme de Paula',
            'Klaus Corrêa Alves',
            'Guilherme Rigatti',
            'Matheus C. Schneider',
            'Eduardo Lescano',
            'Thiago Crestani Gajko',
            'Wendell Freitas da Silva',
            'Juan Wander Chaves',
            'Victor de Campes Previdi',
        ],
        'redsocks' => [
            'Guilherme Gomes',
            'Lucas Moraes',
            'Maximiliano Quadros Ferreira',
            'Lucas Santos da Silva',
            'Jonathan Celintano Pineiro',
            'Jonathan Carvalho de Barros',
            'Robson Rodrigues Soares',
            'Gabriel Roesler Morais',
            'Tafarel Rodrigues',
            'Felipe Todeschini Tonelo',
        ],
        'bitcoin' => [
            'Italo Dal Castel Rocha',
            'Victor Garcia Santos',
            'Gabriel de Paula',
            'João Henrique Martins Bock',
            'Bernardo Silva Bampi',
            'Kevyn William da Silva',
            'Styliano Drago Vlassis',
            'Elias Carvalho Oliveira',
            'Guilherme Walper da Cunha',
            'Luciano Harres Braga',
        ],
    ],
];
