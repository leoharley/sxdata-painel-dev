<?php
/**
 * Leva da evolução para a produção os formulários estruturados e as entrevistas coletadas neles.
 *
 * Roda na VPS Hostinger, com os dois ambientes no mesmo PostgreSQL:
 *
 *   sudo php migrar-dados-evolucao-producao.php [opções]            simulação (não grava nada)
 *   sudo php migrar-dados-evolucao-producao.php --executar [opções] grava
 *
 * Opções:
 *   --formularios=20,21,28        ids na evolução (só formulários estruturados). Padrão: 20,21,28 (JMC).
 *   --excluir-usuarios=a,b        usernames cujas entrevistas ficam na evolução. Padrão: testejmc1,testejmc2.
 *   --desde=AAAA-MM-DD            só entrevistas iniciadas a partir desta data (ex.: início do campo).
 *   --sem-midias                  não copia fotos e áudios.
 *   --origem=evolucao --destino=producao       ambientes (banco sxdata_<amb>, senha em /root/.sxdata_<amb>_db_password,
 *                                              uploads em /var/www/<amb>/painel/uploads).
 *   --origem-db=, --destino-db=, --origem-uploads=, --destino-uploads=   trocam o banco ou a pasta (ensaio).
 *
 * O que faz:
 *   - Aplicadores: casados pelo username. Quem não existe na produção é criado com a mesma senha (hash),
 *     sem 2FA. E-mail que já é de outro usuário da produção fica vazio (aviso).
 *   - Formulários: casados pela tabela de controle ou pelo título; se não existir, é criado com id novo.
 *     As versões publicadas (estrutura_versoes) entram com o id do formulário na produção; versão de mesmo
 *     número com definição diferente interrompe tudo.
 *   - Entrevistas (form_responses), moradores, repetições e respostas estruturadas entram com ids novos.
 *     Entrevista cujo client_id já existe na produção não é copiada de novo.
 *   - Tudo numa transação. A tabela migracao_evolucao (criada na produção) guarda origem -> destino,
 *     então rodar de novo só leva o que ainda não foi.
 *   - Depois do commit, copia as mídias (uploads/photos e uploads/audios) que faltam na produção,
 *     com o dono e o contexto SELinux da pasta de destino. Arquivo de mesmo nome e conteúdo diferente
 *     não é sobrescrito (aviso).
 */

if (PHP_SAPI !== 'cli') { exit(1); }
error_reporting(E_ALL);
mb_internal_encoding('UTF-8');

// ---------------------------------------------------------------------------
// Opções
// ---------------------------------------------------------------------------
$op = getopt('', ['executar', 'sem-midias', 'formularios:', 'excluir-usuarios:', 'desde:', 'origem:', 'destino:',
    'origem-db:', 'destino-db:', 'origem-uploads:', 'destino-uploads:', 'ajuda']);
if (isset($op['ajuda'])) { echo preg_replace('/^ ?\* ?/m', '', explode('*/', explode('/**', file_get_contents(__FILE__))[1])[0]); exit(0); }

$EXECUTAR = isset($op['executar']);
$MIDIAS = !isset($op['sem-midias']);
$FORMS = array_values(array_filter(array_map('intval', explode(',', $op['formularios'] ?? '20,21,28'))));
$EXCLUIR = array_values(array_filter(array_map('trim', explode(',', $op['excluir-usuarios'] ?? 'testejmc1,testejmc2')), 'strlen'));
$DESDE = $op['desde'] ?? NULL;
if ($DESDE !== NULL && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $DESDE)) { falha('--desde deve ser AAAA-MM-DD.'); }
$AMB_O = $op['origem'] ?? 'evolucao';
$AMB_D = $op['destino'] ?? 'producao';
if ($AMB_O === $AMB_D && ($op['origem-db'] ?? '') === ($op['destino-db'] ?? '')) { falha('Origem e destino iguais.'); }

$avisos = [];
function aviso($m) { global $avisos; $avisos[] = $m; fwrite(STDOUT, "  ! $m\n"); }
function info($m) { fwrite(STDOUT, "$m\n"); }
function falha($m) { fwrite(STDERR, "ERRO: $m\n"); exit(1); }

function conectar($amb, $db) {
    $arq = "/root/.sxdata_{$amb}_db_password";
    if (!is_readable($arq)) { falha("Sem a senha do banco em $arq (rode com sudo)."); }
    $role = "sxdata_$amb";
    try {
        $pdo = new PDO("pgsql:host=127.0.0.1;dbname=$db", $role, trim(file_get_contents($arq)), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => FALSE,
        ]);
    } catch (PDOException $e) { falha("Não conectou em $db como $role: " . $e->getMessage()); }
    $pdo->exec("SET client_encoding = 'UTF8'");
    return $pdo;
}

$O = conectar($AMB_O, $op['origem-db'] ?? "sxdata_$AMB_O");
$D = conectar($AMB_D, $op['destino-db'] ?? "sxdata_$AMB_D");
$UP_O = rtrim($op['origem-uploads'] ?? "/var/www/$AMB_O/painel/uploads", '/');
$UP_D = rtrim($op['destino-uploads'] ?? "/var/www/$AMB_D/painel/uploads", '/');

info(($EXECUTAR ? 'EXECUÇÃO' : 'SIMULAÇÃO (nada é gravado; use --executar)') . " — $AMB_O -> $AMB_D");
info('Formulários: ' . implode(', ', $FORMS) . ' | sem as entrevistas de: ' . ($EXCLUIR ? implode(', ', $EXCLUIR) : '(ninguém)')
    . ($DESDE ? " | desde $DESDE" : '') . ($MIDIAS ? '' : ' | sem mídias'));

// ---------------------------------------------------------------------------
// Utilitários de banco
// ---------------------------------------------------------------------------
function todos(PDO $c, $sql, array $p = []) { $s = $c->prepare($sql); executar($s, $p); return $s->fetchAll(); }
function um(PDO $c, $sql, array $p = []) { $s = $c->prepare($sql); executar($s, $p); $r = $s->fetch(); return $r === FALSE ? NULL : $r; }
function executar(PDOStatement $s, array $p) {
    $i = 1;
    foreach ($p as $v) {
        $t = is_bool($v) ? PDO::PARAM_BOOL : (is_null($v) ? PDO::PARAM_NULL : (is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR));
        $s->bindValue($i++, $v, $t);
    }
    $s->execute();
}
function colunas(PDO $c, $tabela) {
    return array_column(todos($c, "SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? ORDER BY ordinal_position", [$tabela]), 'column_name');
}
function existe_tabela(PDO $c, $t) { return (bool) um($c, "SELECT 1 AS x FROM information_schema.tables WHERE table_schema = 'public' AND table_name = ?", [$t]); }

// Colunas copiadas: as que existem nos dois lados (menos o id). Coluna só da origem com valor vira aviso.
$COLS = [];
function cols_comuns($t) {
    global $COLS, $O, $D;
    if (!isset($COLS[$t])) {
        $co = colunas($O, $t); $cd = colunas($D, $t);
        $COLS[$t] = ['comuns' => array_values(array_diff(array_intersect($co, $cd), ['id'])), 'so_origem' => array_values(array_diff($co, $cd))];
    }
    return $COLS[$t];
}

/** INSERT no destino com as colunas comuns; $troca sobrescreve valores (remapeados). Devolve o id novo. */
$simulado = -1;
function inserir($t, array $linha, array $troca) {
    global $D, $EXECUTAR, $simulado;
    $c = cols_comuns($t);
    foreach ($c['so_origem'] as $x) {
        if ($x !== 'id' && isset($linha[$x]) && $linha[$x] !== NULL && $linha[$x] !== '') {
            aviso("$t.$x existe só na evolução e não é copiada (valor em $t id {$linha['id']}).");
        }
    }
    $vals = [];
    foreach ($c['comuns'] as $col) { $vals[$col] = array_key_exists($col, $troca) ? $troca[$col] : ($linha[$col] ?? NULL); }
    if (!$EXECUTAR) { return $simulado--; }
    $sql = 'INSERT INTO ' . $t . ' (' . implode(', ', array_map(function ($x) { return '"' . $x . '"'; }, array_keys($vals)))
         . ') VALUES (' . implode(', ', array_fill(0, count($vals), '?')) . ') RETURNING id';
    $s = $D->prepare($sql); executar($s, array_values($vals));
    return (int) $s->fetchColumn();
}

// ---------------------------------------------------------------------------
// Conferência do destino
// ---------------------------------------------------------------------------
foreach (['questionnaires', 'estrutura_versoes', 'form_responses', 'moradores', 'repeticoes', 'respostas_estruturadas', 'users', 'audit_log'] as $t) {
    if (!existe_tabela($D, $t)) { falha("A tabela $t não existe no destino: aplique as migrações (sql/estruturado_migration.sql, sql/conjuntos_migration.sql, sql/robustez_migration.sql) antes."); }
}
foreach (['formato', 'estrutura_fonte', 'estrutura_versao'] as $x) {
    if (!in_array($x, colunas($D, 'questionnaires'), TRUE)) { falha("questionnaires.$x não existe no destino: falta sql/estruturado_migration.sql."); }
}
foreach (['client_id', 'estrutura_versao_id', 'calculados', 'alertas', 'revisao_status'] as $x) {
    if (!in_array($x, colunas($D, 'form_responses'), TRUE)) { falha("form_responses.$x não existe no destino: falta aplicar as migrações."); }
}

// Mapa origem -> destino (tabela de controle na produção; na simulação, só em memória)
$MAPA = [];
if (existe_tabela($D, 'migracao_evolucao')) {
    foreach (todos($D, 'SELECT tabela, origem_id, destino_id FROM migracao_evolucao') as $m) { $MAPA[$m['tabela']][(int) $m['origem_id']] = (int) $m['destino_id']; }
} elseif ($EXECUTAR) {
    $D->exec('CREATE TABLE migracao_evolucao (tabela VARCHAR(60) NOT NULL, origem_id BIGINT NOT NULL, destino_id BIGINT NOT NULL,
        migrado_em TIMESTAMP NOT NULL DEFAULT NOW(), PRIMARY KEY (tabela, origem_id))');
}
function mapeado($t, $id) { global $MAPA; return $MAPA[$t][(int) $id] ?? NULL; }
function mapear($t, $o, $d) {
    global $MAPA, $D, $EXECUTAR;
    $MAPA[$t][(int) $o] = (int) $d;
    if ($EXECUTAR) { executar($D->prepare('INSERT INTO migracao_evolucao (tabela, origem_id, destino_id) VALUES (?, ?, ?)'), [$t, (int) $o, (int) $d]); }
}

$conta = ['usuarios_novos' => 0, 'usuarios_casados' => 0, 'formularios_novos' => 0, 'formularios_casados' => 0, 'versoes' => 0,
    'entrevistas' => 0, 'entrevistas_ja' => 0, 'moradores' => 0, 'repeticoes' => 0, 'respostas' => 0, 'midias' => 0, 'midias_ja' => 0];

if ($EXECUTAR) { $D->beginTransaction(); }
try {
    // -----------------------------------------------------------------------
    // Formulários selecionados
    // -----------------------------------------------------------------------
    $forms = [];
    foreach ($FORMS as $fid) {
        $q = um($O, 'SELECT * FROM questionnaires WHERE id = ?', [$fid]);
        if (!$q) { falha("Formulário $fid não existe na evolução."); }
        if ($q['formato'] !== 'estruturado') { falha("Formulário $fid ({$q['title']}) não é estruturado: este script só leva estruturados."); }
        $forms[$fid] = $q;
    }

    // Entrevistas a levar
    $ex_ids = $EXCLUIR ? array_column(todos($O, 'SELECT id FROM users WHERE username IN (' . implode(',', array_fill(0, count($EXCLUIR), '?')) . ')', $EXCLUIR), 'id') : [];
    $sql = 'SELECT * FROM form_responses WHERE questionnaire_id IN (' . implode(',', array_map('intval', $FORMS)) . ')';
    if ($ex_ids) { $sql .= ' AND (applied_by IS NULL OR applied_by NOT IN (' . implode(',', array_map('intval', $ex_ids)) . '))'; }
    if ($DESDE) { $sql .= " AND COALESCE(started_at, completed_at, created_at) >= '$DESDE'"; }
    $entrevistas = todos($O, $sql . ' ORDER BY id');
    $excluidas = $ex_ids ? (int) um($O, 'SELECT COUNT(*) AS n FROM form_responses WHERE questionnaire_id IN (' . implode(',', array_map('intval', $FORMS)) . ') AND applied_by IN (' . implode(',', array_map('intval', $ex_ids)) . ')')['n'] : 0;
    info(count($entrevistas) . ' entrevista(s) selecionada(s)' . ($excluidas ? "; $excluidas dos usuários excluídos ficam na evolução" : '') . '.');

    // -----------------------------------------------------------------------
    // Usuários (aplicadores, quem criou/publicou/revisou)
    // -----------------------------------------------------------------------
    $uids = [];
    foreach ($forms as $q) { $uids[] = $q['created_by']; }
    foreach ($FORMS as $fid) { foreach (todos($O, 'SELECT publicado_por FROM estrutura_versoes WHERE questionnaire_id = ?', [$fid]) as $v) { $uids[] = $v['publicado_por']; } }
    foreach ($entrevistas as $e) { $uids[] = $e['applied_by']; $uids[] = $e['revisado_por'] ?? NULL; }
    $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
    $U = [];
    foreach ($uids as $uid) {
        $u = um($O, 'SELECT * FROM users WHERE id = ?', [$uid]);
        if (!$u) { continue; }
        $dest = um($D, 'SELECT id FROM users WHERE username = ?', [$u['username']]);
        if ($dest) { $U[$uid] = (int) $dest['id']; $conta['usuarios_casados']++; continue; }
        if (in_array($u['username'], $EXCLUIR, TRUE)) { $U[$uid] = NULL; continue; }
        $email = $u['email'];
        if ($email !== NULL && $email !== '' && um($D, 'SELECT id FROM users WHERE lower(email) = lower(?)', [$email])) {
            aviso("Usuário {$u['username']}: o e-mail já é de outro usuário da produção; criado sem e-mail.");
            $email = NULL;
        }
        $troca = ['email' => $email, 'totp_secret' => NULL, 'totp_ativo' => FALSE, 'totp_ultimo_passo' => NULL,
            'falhas_login' => 0, 'bloqueado_ate' => NULL, 'deleted_by' => NULL];
        $U[$uid] = inserir('users', $u, $troca);
        $conta['usuarios_novos']++;
        info("  usuário novo na produção: {$u['username']} ({$u['role']})");
    }
    $usr = function ($id) use ($U) { return $id === NULL ? NULL : ($U[(int) $id] ?? NULL); };

    // -----------------------------------------------------------------------
    // Formulários e versões publicadas
    // -----------------------------------------------------------------------
    $F = []; $V = [];
    foreach ($forms as $fid => $q) {
        $dest = mapeado('questionnaires', $fid);
        if ($dest === NULL) {
            $achado = um($D, "SELECT id FROM questionnaires WHERE title = ? AND formato = 'estruturado' ORDER BY id LIMIT 1", [$q['title']]);
            if ($achado) {
                $dest = (int) $achado['id'];
                aviso("Formulário \"{$q['title']}\" já existe na produção (id $dest): as versões são conferidas contra ele.");
                $conta['formularios_casados']++;
            } else {
                $proj = NULL;
                if ($q['project_id']) {
                    $p = um($O, 'SELECT name FROM projects WHERE id = ?', [$q['project_id']]);
                    $pd = $p ? um($D, 'SELECT id FROM projects WHERE name = ?', [$p['name']]) : NULL;
                    if ($pd) { $proj = (int) $pd['id']; } else { aviso("Projeto do formulário $fid não existe na produção: o formulário fica sem projeto."); }
                }
                $dest = inserir('questionnaires', $q, ['created_by' => $usr($q['created_by']), 'project_id' => $proj, 'aplicadores' => NULL]);
                $conta['formularios_novos']++;
                if ($q['aplicadores']) { aviso("Formulário $fid tinha lista de aplicadores; na produção fica liberado para todos (ajuste no painel)."); }
            }
            mapear('questionnaires', $fid, $dest);
        }
        $F[$fid] = $dest;
        info("  formulário $fid -> produção " . ($dest < 0 ? '(novo)' : $dest) . ": {$q['title']}");

        foreach (todos($O, 'SELECT * FROM estrutura_versoes WHERE questionnaire_id = ? ORDER BY versao', [$fid]) as $v) {
            $vd = mapeado('estrutura_versoes', $v['id']);
            $def = json_decode($v['definicao'], TRUE);
            $def['questionario_id'] = $dest;
            if ($vd === NULL && $dest > 0) {
                $ja = um($D, 'SELECT id, definicao FROM estrutura_versoes WHERE questionnaire_id = ? AND versao = ?', [$dest, $v['versao']]);
                if ($ja) {
                    $outra = json_decode($ja['definicao'], TRUE); $outra['questionario_id'] = $dest;
                    unset($outra['versao'], $def['versao']);
                    if ($outra != $def) { throw new RuntimeException("A versão {$v['versao']} do formulário {$q['title']} já existe na produção com outra definição. Resolva antes de migrar."); }
                    $vd = (int) $ja['id'];
                    mapear('estrutura_versoes', $v['id'], $vd);
                }
            }
            if ($vd === NULL) {
                $def['versao'] = (int) $v['versao'];
                $vd = inserir('estrutura_versoes', $v, ['questionnaire_id' => $dest, 'publicado_por' => $usr($v['publicado_por']),
                    'definicao' => json_encode($def, JSON_UNESCAPED_UNICODE)]);
                mapear('estrutura_versoes', $v['id'], $vd);
                $conta['versoes']++;
            }
            $V[(int) $v['id']] = $vd;
        }
        // Rascunho e versão publicada acompanham a evolução, se ela estiver à frente
        if ($EXECUTAR) {
            executar($D->prepare('UPDATE questionnaires SET estrutura_fonte = ?, estrutura_versao = GREATEST(COALESCE(estrutura_versao, 0), ?), status = ?, updated_at = NOW() WHERE id = ?'),
                [$q['estrutura_fonte'], (int) $q['estrutura_versao'], $q['status'], $dest]);
        }
    }

    // Códigos das questões de foto (por versão), para achar as fotos nas respostas
    $fotos_por_versao = [];
    foreach (todos($O, 'SELECT id, definicao FROM estrutura_versoes WHERE questionnaire_id IN (' . implode(',', array_map('intval', $FORMS)) . ')') as $v) {
        $cods = [];
        foreach (json_decode($v['definicao'], TRUE)['etapas'] ?? [] as $et) {
            foreach ($et['perguntas'] ?? [] as $p) { if (($p['tipo'] ?? '') === 'foto') { $cods[] = $p['codigo']; } }
        }
        $fotos_por_versao[(int) $v['id']] = $cods;
    }

    // -----------------------------------------------------------------------
    // Entrevistas
    // -----------------------------------------------------------------------
    $midias = [];
    foreach ($entrevistas as $e) {
        $eid = (int) $e['id'];
        if (mapeado('form_responses', $eid) !== NULL) { $conta['entrevistas_ja']++; continue; }
        if (!empty($e['client_id'])) {
            $ja = um($D, 'SELECT id FROM form_responses WHERE client_id = ?', [$e['client_id']]);
            if ($ja) {
                aviso("Entrevista $eid (client_id {$e['client_id']}) já está na produção (id {$ja['id']}): não copiada.");
                mapear('form_responses', $eid, $ja['id']);
                $conta['entrevistas_ja']++;
                continue;
            }
        }
        $troca = ['questionnaire_id' => $F[(int) $e['questionnaire_id']], 'applied_by' => $usr($e['applied_by']),
            'estrutura_versao_id' => $e['estrutura_versao_id'] ? ($V[(int) $e['estrutura_versao_id']] ?? NULL) : NULL,
            'revisado_por' => $usr($e['revisado_por'] ?? NULL)];
        foreach (['entrevistado_id' => 'entrevistado cadastrado', 'field_point_id' => 'ponto de campo', 'public_link_id' => 'link público'] as $col => $nome) {
            if (!empty($e[$col])) { aviso("Entrevista $eid: $nome ($col {$e[$col]}) não é levado; fica vazio na produção."); $troca[$col] = NULL; }
        }
        if ($e['estrutura_versao_id'] && $troca['estrutura_versao_id'] === NULL) { throw new RuntimeException("Entrevista $eid aponta para uma versão fora dos formulários escolhidos."); }
        $nid = inserir('form_responses', $e, $troca);
        mapear('form_responses', $eid, $nid);
        $conta['entrevistas']++;

        $M = [];
        foreach (todos($O, 'SELECT * FROM moradores WHERE form_response_id = ? ORDER BY id', [$eid]) as $m) {
            $M[(int) $m['id']] = inserir('moradores', $m, ['form_response_id' => $nid]);
            $conta['moradores']++;
        }
        $R = [];
        foreach (todos($O, 'SELECT * FROM repeticoes WHERE form_response_id = ? ORDER BY id', [$eid]) as $r) {
            $R[(int) $r['id']] = inserir('repeticoes', $r, ['form_response_id' => $nid]);
            $conta['repeticoes']++;
        }
        $fotos = $fotos_por_versao[(int) $e['estrutura_versao_id']] ?? [];
        foreach (todos($O, 'SELECT * FROM respostas_estruturadas WHERE form_response_id = ? ORDER BY id', [$eid]) as $r) {
            inserir('respostas_estruturadas', $r, ['form_response_id' => $nid,
                'morador_id' => $r['morador_id'] ? $M[(int) $r['morador_id']] : NULL,
                'repeticao_id' => $r['repeticao_id'] ? $R[(int) $r['repeticao_id']] : NULL]);
            $conta['respostas']++;
            if (in_array($r['codigo'], $fotos, TRUE)) {
                $v = json_decode((string) $r['valor'], TRUE);
                if (is_string($v) && $v !== '') { $midias[] = ['photos', $v]; }
            }
        }
        foreach (['photo_path' => 'photos', 'photo_path_2' => 'photos', 'audio_path' => 'audios'] as $col => $pasta) {
            if (!empty($e[$col])) { $midias[] = [$pasta, basename($e[$col])]; }
        }
    }

    if ($EXECUTAR) {
        executar($D->prepare("INSERT INTO audit_log (user_id, username, papel, acao, entidade, entidade_id, descricao, depois, ip)
            VALUES (NULL, 'manutencao', 'administrador', 'migrar', 'evolucao', NULL, ?, ?::jsonb, 'vps')"),
            ['Dados da evolução trazidos para a produção: ' . count($FORMS) . ' formulário(s) estruturado(s) e ' . $conta['entrevistas'] . ' entrevista(s).',
             json_encode(['formularios' => $FORMS, 'excluidos' => $EXCLUIR, 'desde' => $DESDE] + $conta, JSON_UNESCAPED_UNICODE)]);
        $D->commit();
    }
} catch (Throwable $t) {
    if ($EXECUTAR && $D->inTransaction()) { $D->rollBack(); }
    falha($t->getMessage() . ($EXECUTAR ? ' (nada foi gravado: transação desfeita)' : ''));
}

// ---------------------------------------------------------------------------
// Mídias (depois do commit; rodar de novo completa o que faltar)
// ---------------------------------------------------------------------------
if ($MIDIAS && $midias) {
    $lista = [];
    foreach ($midias as $m) {
        list($pasta, $nome) = $m;
        if ($nome === '' || strpbrk($nome, '/\\') !== FALSE) { continue; }
        $nomes = [$nome];
        // Áudio do app web gravado em segmentos: audio_web_<sessão>_p<n>.<ext>
        if ($pasta === 'audios' && preg_match('/^(audio_web_[A-Za-z0-9\-]+)_p\d+\.([a-z0-9]+)$/i', $nome, $mm)) {
            $seg = glob("$UP_O/audios/{$mm[1]}_p*.{$mm[2]}") ?: [];
            if ($seg) { $nomes = array_map('basename', $seg); }
        }
        foreach ($nomes as $n) { $lista["$pasta/$n"] = [$pasta, $n]; }
    }
    $faltam_origem = 0;
    foreach ($lista as list($pasta, $n)) {
        $de = "$UP_O/$pasta/$n"; $para = "$UP_D/$pasta/$n";
        if (!is_file($de)) { $faltam_origem++; aviso("Mídia citada mas ausente na evolução: $pasta/$n"); continue; }
        if (is_file($para)) {
            if (hash_file('sha256', $de) !== hash_file('sha256', $para)) { aviso("Mídia $pasta/$n já existe na produção com outro conteúdo: mantida a da produção."); }
            $conta['midias_ja']++;
            continue;
        }
        if ($EXECUTAR) {
            if (!is_dir("$UP_D/$pasta")) { falha("Pasta $UP_D/$pasta não existe."); }
            if (!copy($de, $para)) { aviso("Não copiou $pasta/$n."); continue; }
            $st = stat("$UP_D/$pasta");
            @chown($para, $st['uid']); @chgrp($para, $st['gid']); @chmod($para, 0644);
        }
        $conta['midias']++;
    }
    if ($EXECUTAR && $conta['midias'] && is_executable('/usr/sbin/restorecon')) { exec('/usr/sbin/restorecon -R ' . escapeshellarg("$UP_D/photos") . ' ' . escapeshellarg("$UP_D/audios")); }
}

// ---------------------------------------------------------------------------
info('');
info(($EXECUTAR ? 'Gravado' : 'Seria gravado') . ':');
foreach ($conta as $k => $v) { info(sprintf('  %-22s %d', $k, $v)); }
info(count($avisos) ? count($avisos) . ' aviso(s) acima (linhas com "!").' : 'Sem avisos.');
if (!$EXECUTAR) { info('Nada foi gravado. Para gravar: sudo php ' . basename(__FILE__) . ' --executar ' . implode(' ', array_slice($argv, 1))); }
