<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Client_analytics_model
 *
 * Estatisticas do painel do cliente calculadas DIRETO do banco.
 *
 * Nao depende da OpenAI nem de nenhuma geracao manual: os numeros sao
 * lidos das respostas no momento em que a pagina e aberta, entao o
 * cliente acompanha a coleta em tempo real.
 *
 * As analises de IA (ai_statistical_analyses) continuam existindo e
 * aparecem como secao adicional quando o administrador as gerar.
 */
class Client_analytics_model extends CI_Model {

    public function __construct() {
        parent::__construct();
    }

    /**
     * Projetos aos quais um cliente tem acesso.
     */
    public function get_client_project_ids($user_id) {
        $rows = $this->db->select('project_id')
                         ->where('user_id', (int) $user_id)
                         ->get('project_clients')
                         ->result();

        return array_map(function ($r) { return (int) $r->project_id; }, $rows);
    }

    /**
     * Questionarios dos projetos informados.
     *
     * NAO filtra por status: um questionario pausado/inativo que ja foi
     * aplicado continua tendo resultados que interessam ao cliente.
     */
    public function get_questionnaires_for_projects($project_ids) {
        if (empty($project_ids)) {
            return array();
        }

        $this->db->select('q.id, q.title, q.description, q.status, q.project_id, p.name as project_name');
        $this->db->from('questionnaires q');
        $this->db->join('projects p', 'q.project_id = p.id', 'left');
        $this->db->where_in('q.project_id', $project_ids);
        $this->db->order_by('q.title', 'ASC');

        return $this->db->get()->result();
    }

    /** Questionarios pelos IDs (os liberados ao cliente), mesmo formato acima. */
    public function get_questionnaires_by_ids($ids) {
        if (empty($ids)) {
            return array();
        }

        $this->db->select('q.id, q.title, q.description, q.status, q.project_id, p.name as project_name');
        $this->db->from('questionnaires q');
        $this->db->join('projects p', 'q.project_id = p.id', 'left');
        $this->db->where_in('q.id', array_map('intval', $ids));
        $this->db->order_by('q.title', 'ASC');

        return $this->db->get()->result();
    }

    /**
     * Numeros gerais da coleta de um questionario.
     */
    public function get_overview($questionnaire_id, $filtros = array()) {
        $this->db->select('
            COUNT(fr.id) as total_responses,
            COUNT(DISTINCT fr.applied_by) as total_applicators,
            COUNT(DISTINCT fr.location_name) as total_locations,
            MIN(fr.completed_at) as first_response,
            MAX(fr.completed_at) as last_response
        ');
        $this->db->from('form_responses fr');
        $this->db->where('fr.questionnaire_id', (int) $questionnaire_id);
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->_aplicar_periodo($filtros);

        $row = $this->db->get()->row();

        return array(
            'total_responses'   => $row ? (int) $row->total_responses : 0,
            'total_applicators' => $row ? (int) $row->total_applicators : 0,
            'total_locations'   => $row ? (int) $row->total_locations : 0,
            'first_response'    => $row ? $row->first_response : null,
            'last_response'     => $row ? $row->last_response : null,
        );
    }

    /**
     * Respostas por dia, para o grafico de evolucao da coleta.
     */
    public function get_responses_by_day($questionnaire_id, $days = 30) {
        $this->db->select('DATE(fr.completed_at) as dia, COUNT(fr.id) as total');
        $this->db->from('form_responses fr');
        $this->db->where('fr.questionnaire_id', (int) $questionnaire_id);
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->db->where('fr.completed_at >=', date('Y-m-d', strtotime('-' . (int) $days . ' days')));
        $this->db->group_by('DATE(fr.completed_at)');
        $this->db->order_by('dia', 'ASC');

        $rows = $this->db->get()->result();

        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'dia'   => $r->dia,
                'total' => (int) $r->total,
            );
        }

        return $out;
    }

    /**
     * Cobertura por local.
     */
    public function get_coverage_by_location($questionnaire_id, $limit = 15) {
        $this->db->select('COALESCE(NULLIF(TRIM(fr.location_name), \'\'), \'Nao informado\') as rotulo,
                           COUNT(fr.id) as total', FALSE);
        $this->db->from('form_responses fr');
        $this->db->where('fr.questionnaire_id', (int) $questionnaire_id);
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->db->group_by('COALESCE(NULLIF(TRIM(fr.location_name), \'\'), \'Nao informado\')', FALSE);
        $this->db->order_by('total', 'DESC');
        $this->db->limit((int) $limit);

        return $this->_to_label_rows($this->db->get()->result());
    }

    /**
     * Cobertura por aplicador.
     */
    public function get_coverage_by_applicator($questionnaire_id, $limit = 15) {
        // Coletas por QR Code não têm aplicador: aparecem agrupadas com nome próprio
        $rotulo = $this->db->field_exists('origin', 'form_responses')
            ? "CASE WHEN fr.origin = 'qrcode' THEN 'Coleta pública (QR Code)' ELSE COALESCE(u.full_name, 'Não identificado') END"
            : "COALESCE(u.full_name, 'Não identificado')";

        $this->db->select($rotulo . ' as rotulo, COUNT(fr.id) as total', FALSE);
        $this->db->from('form_responses fr');
        $this->db->join('users u', 'fr.applied_by = u.id', 'left');
        $this->db->where('fr.questionnaire_id', (int) $questionnaire_id);
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->db->group_by($rotulo, FALSE);
        $this->db->order_by('total', 'DESC');
        $this->db->limit((int) $limit);

        return $this->_to_label_rows($this->db->get()->result());
    }

    /**
     * Distribuicao das respostas de cada pergunta fechada
     * (radio, checkbox, select) e resumo das numericas.
     */
    public function get_question_breakdown($questionnaire_id, $filtros = array()) {
        if ($this->_estruturado($questionnaire_id)) {
            return $this->_breakdown_estruturado($questionnaire_id, $filtros);
        }

        $this->db->select('id, question_text, question_type, order_index');
        $this->db->from('questions');
        $this->db->where('questionnaire_id', (int) $questionnaire_id);
        $this->db->order_by('order_index', 'ASC');

        $questions = $this->db->get()->result();

        $out = array();

        foreach ($questions as $question) {
            $tipo = $question->question_type;

            if (in_array($tipo, array('radio', 'select', 'checkbox'))) {
                $dados = $this->_options_distribution($question->id, $filtros);
            } elseif ($tipo === 'number') {
                $dados = $this->_number_summary($question->id, $filtros);
            } else {
                continue; // texto/data entram no bloco de respostas abertas
            }

            if (empty($dados['linhas']) && empty($dados['resumo'])) {
                continue; // pergunta ainda sem resposta
            }

            $out[] = array(
                'question_id'   => (int) $question->id,
                'question_text' => $question->question_text,
                'question_type' => $tipo,
                'total'         => $dados['total'],
                'linhas'        => $dados['linhas'],
                'resumo'        => $dados['resumo'],
            );
        }

        return $out;
    }

    /**
     * Respostas abertas (texto), das mais recentes para as mais antigas.
     */
    public function get_open_answers($questionnaire_id, $limit = 50, $filtros = array()) {
        // Nos estruturados os textos livres são nomes, IDs, endereços e
        // telefones das famílias: não vão para o painel do cliente.
        if ($this->_estruturado($questionnaire_id)) {
            return array();
        }

        $this->db->select('q.id as question_id, q.question_text, qr.response_text, fr.completed_at');
        $this->db->from('question_responses qr');
        $this->db->join('questions q', 'qr.question_id = q.id', 'inner');
        $this->db->join('form_responses fr', 'qr.form_response_id = fr.id', 'inner');
        $this->db->where('q.questionnaire_id', (int) $questionnaire_id);
        $this->db->where_in('q.question_type', array('text', 'textarea'));
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->db->where('TRIM(COALESCE(qr.response_text, \'\')) <> \'\'', NULL, FALSE);
        $this->_aplicar_periodo($filtros);
        $this->db->order_by('fr.completed_at', 'DESC');
        $this->db->limit((int) $limit);

        $rows = $this->db->get()->result();

        $agrupado = array();
        foreach ($rows as $r) {
            $qid = (int) $r->question_id;
            if (!isset($agrupado[$qid])) {
                $agrupado[$qid] = array(
                    'question_text' => $r->question_text,
                    'respostas'     => array(),
                );
            }
            $agrupado[$qid]['respostas'][] = array(
                'texto' => $r->response_text,
                'data'  => $r->completed_at,
            );
        }

        return array_values($agrupado);
    }

    // ------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------

    /** Formulário estruturado grava em respostas_estruturadas, não em question_responses. */
    private function _estruturado($questionnaire_id) {
        static $cache = array();
        $id = (int) $questionnaire_id;
        if (!isset($cache[$id])) {
            $q = $this->db->field_exists('formato', 'questionnaires')
                ? $this->db->select('formato')->where('id', $id)->get('questionnaires')->row()
                : NULL;
            $cache[$id] = $q && $q->formato === 'estruturado';
        }
        return $cache[$id];
    }

    /**
     * Resultados por pergunta de um formulário estruturado, no mesmo formato
     * de get_question_breakdown: escolhas (única/múltipla) viram distribuição
     * pelo texto da opção; números e valores calculados viram média/mín/máx.
     * Textos, datas, CPF, telefone, foto e coordenadas ficam de fora.
     * Perguntas por morador contam cada morador; as de item, cada item.
     */
    private function _breakdown_estruturado($questionnaire_id, $filtros = array()) {
        $this->load->model('Estruturado_model');
        $versao = $this->Estruturado_model->versao($questionnaire_id);
        $definicao = $versao ? $versao->definicao : NULL;
        if (empty($definicao['etapas'])) {
            return array();
        }

        $perguntas = array();
        foreach ($definicao['etapas'] as $etapa) {
            $nivel = $etapa['nivel'] ?? 'domicilio';
            foreach ($etapa['perguntas'] ?? array() as $p) {
                $tipo = $p['tipo'] ?? '';
                if (!empty($p['oculta'])) {
                    continue;
                }
                if (in_array($tipo, array('unica', 'multipla'), TRUE)) {
                    $p['_modo'] = 'opcoes';
                } elseif (in_array($tipo, array('inteiro', 'decimal', 'moeda'), TRUE)
                    || ($tipo === 'calculado' && in_array($p['formato'] ?? '', array('moeda', 'decimal', 'inteiro'), TRUE))) {
                    $p['_modo'] = 'numero';
                } else {
                    continue;
                }
                $p['_nivel'] = $nivel;
                $perguntas[$p['codigo']] = $p;
            }
        }
        if (!$perguntas) {
            return array();
        }

        $this->db->select('re.codigo, re.valor, re.valor_numero, re.nsnr');
        $this->db->from('respostas_estruturadas re');
        $this->db->join('form_responses fr', 're.form_response_id = fr.id', 'inner');
        $this->db->where('fr.questionnaire_id', (int) $questionnaire_id);
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->db->where_in('re.codigo', array_keys($perguntas));
        $this->_aplicar_periodo($filtros);
        $por_codigo = array();
        foreach ($this->db->get()->result() as $r) {
            $por_codigo[$r->codigo][] = $r;
        }

        $out = array();
        foreach ($perguntas as $codigo => $p) {
            if (empty($por_codigo[$codigo])) {
                continue; // pergunta ainda sem resposta
            }
            $dados = $p['_modo'] === 'opcoes'
                ? $this->_opcoes_estruturado($p, $por_codigo[$codigo])
                : $this->_numero_estruturado($por_codigo[$codigo]);
            if (empty($dados['linhas']) && empty($dados['resumo'])) {
                continue;
            }
            $out[] = array(
                'question_id'   => 0,
                'question_text' => $this->_texto_estruturado($p),
                'question_type' => $p['_modo'] === 'opcoes' ? ($p['tipo'] === 'multipla' ? 'checkbox' : 'radio') : 'number',
                'total'         => $dados['total'],
                'linhas'        => $dados['linhas'],
                'resumo'        => $dados['resumo'],
            );
        }

        return $out;
    }

    /** "22. Qual é a idade de [NOME]?" vira "22. Qual é a idade do(a) morador(a)? (por morador)". */
    private function _texto_estruturado(array $p) {
        $texto = trim((string) ($p['texto'] ?? $p['codigo']));
        $texto = str_replace(array('de [NOME]', 'por [NOME]', '[NOME]'), array('do(a) morador(a)', 'pelo(a) morador(a)', 'o(a) morador(a)'), $texto);
        $texto = mb_strtoupper(mb_substr($texto, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($texto, 1, NULL, 'UTF-8');
        if (!empty($p['numero'])) {
            $texto = $p['numero'] . '. ' . $texto;
        }
        if ($p['_nivel'] === 'morador') {
            $texto .= ' (por morador)';
        } elseif ($p['_nivel'] === 'grupo') {
            $texto .= ' (por item)';
        }
        return $texto;
    }

    private function _opcoes_estruturado(array $p, array $rows) {
        $contagem = array();
        $rotulo_de = array();
        foreach ($p['opcoes'] ?? array() as $o) {
            $texto = trim((string) ($o['texto'] ?? ''));
            if ($texto === '') {
                continue;
            }
            $contagem[$texto] = 0;
            $rotulo_de[(string) ($o['valor'] ?? '')] = $texto;
        }

        $total = 0;
        foreach ($rows as $r) {
            if ($r->nsnr === TRUE || $r->nsnr === 't') {
                $valores = array('NS/NR');
            } else {
                $v = json_decode((string) $r->valor, TRUE);
                $valores = is_array($v) ? $v : ($v === NULL || $v === '' ? array() : array($v));
            }
            if (!$valores) {
                continue;
            }
            $total++;
            foreach ($valores as $v) {
                $v = (string) $v;
                $rotulo = $rotulo_de[$v] ?? ($v === 'NS/NR' ? 'NS/NR' : $this->_legivel($v));
                $contagem[$rotulo] = ($contagem[$rotulo] ?? 0) + 1;
            }
        }
        if ($total === 0) {
            return array('total' => 0, 'linhas' => array(), 'resumo' => array());
        }

        $linhas = array();
        foreach ($contagem as $rotulo => $qtd) {
            $linhas[] = array('rotulo' => $rotulo, 'total' => $qtd, 'percentual' => round(($qtd / $total) * 100, 1));
        }
        return array('total' => $total, 'linhas' => $linhas, 'resumo' => array());
    }

    private function _numero_estruturado(array $rows) {
        $nums = array();
        foreach ($rows as $r) {
            if ($r->nsnr === TRUE || $r->nsnr === 't') {
                continue;
            }
            if ($r->valor_numero !== NULL) {
                $nums[] = (float) $r->valor_numero;
                continue;
            }
            $v = json_decode((string) $r->valor, TRUE);
            if (is_numeric($v)) {
                $nums[] = (float) $v;
            }
        }
        if (!$nums) {
            return array('total' => 0, 'linhas' => array(), 'resumo' => array());
        }
        return array(
            'total'  => count($nums),
            'linhas' => array(),
            'resumo' => array(
                'media'  => round(array_sum($nums) / count($nums), 2),
                'minimo' => min($nums),
                'maximo' => max($nums),
            ),
        );
    }

    /**
     * Distribuicao de opcoes para radio/select/checkbox.
     *
     * selected_options guarda JSON, entao a contagem e feita em PHP.
     */
    private function _options_distribution($question_id, $filtros = array()) {
        $this->db->select('qr.selected_options, qr.response_text');
        $this->db->from('question_responses qr');
        $this->db->join('form_responses fr', 'qr.form_response_id = fr.id', 'inner');
        $this->db->where('qr.question_id', (int) $question_id);
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->_aplicar_periodo($filtros);

        $rows = $this->db->get()->result();

        // O app grava o VALOR da opção ("muito_satisfeito(a)"), e versões
        // diferentes gravaram a mesma opção de jeitos diferentes
        // ("muito_satisfeitoa"). A contagem é pelo TEXTO da opção, na ordem
        // do questionário; o que não casar com nenhuma opção aparece legível.
        $opcoes = $this->db->select('option_text, option_value')
                           ->where('question_id', (int) $question_id)
                           ->order_by('order_index', 'ASC')
                           ->get('question_options')
                           ->result();

        $rotulo_de = array();
        $contagem = array();
        foreach ($opcoes as $o) {
            $texto = trim((string) $o->option_text);
            if ($texto === '') {
                continue;
            }
            $contagem[$texto] = 0;
            $rotulo_de[$this->_normalizar($texto)] = $texto;
            if ($o->option_value !== NULL && trim((string) $o->option_value) !== '') {
                $rotulo_de[$this->_normalizar($o->option_value)] = $texto;
            }
        }

        $total_respondentes = 0;

        foreach ($rows as $r) {
            $valores = $this->_extract_values($r);

            if (empty($valores)) {
                continue;
            }

            $total_respondentes++;

            foreach ($valores as $v) {
                $v = trim((string) $v);
                if ($v === '') {
                    continue;
                }
                $chave = $this->_normalizar($v);
                $rotulo = isset($rotulo_de[$chave]) ? $rotulo_de[$chave] : $this->_legivel($v);
                if (!isset($contagem[$rotulo])) {
                    $contagem[$rotulo] = 0;
                }
                $contagem[$rotulo]++;
            }
        }

        if ($total_respondentes === 0) {
            return array('total' => 0, 'linhas' => array(), 'resumo' => array());
        }

        $linhas = array();
        foreach ($contagem as $rotulo => $qtd) {
            $linhas[] = array(
                'rotulo'     => $rotulo,
                'total'      => $qtd,
                'percentual' => $total_respondentes > 0
                                ? round(($qtd / $total_respondentes) * 100, 1)
                                : 0,
            );
        }

        return array(
            'total'  => $total_respondentes,
            'linhas' => $linhas,
            'resumo' => array(),
        );
    }

    /**
     * Le as opcoes marcadas de um registro, aceitando os formatos
     * que o app pode ter gravado (JSON array, string simples, ou texto).
     */
    private function _extract_values($row) {
        $bruto = $row->selected_options;

        if ($bruto !== NULL && trim((string) $bruto) !== '') {
            $decodificado = json_decode($bruto, true);

            if (is_array($decodificado)) {
                return $decodificado;
            }

            return array($bruto);
        }

        if ($row->response_text !== NULL && trim((string) $row->response_text) !== '') {
            return array($row->response_text);
        }

        return array();
    }

    /**
     * Resumo estatistico de perguntas numericas.
     */
    private function _number_summary($question_id, $filtros = array()) {
        $this->db->select('
            COUNT(qr.response_number) as total,
            AVG(qr.response_number)   as media,
            MIN(qr.response_number)   as minimo,
            MAX(qr.response_number)   as maximo
        ');
        $this->db->from('question_responses qr');
        $this->db->join('form_responses fr', 'qr.form_response_id = fr.id', 'inner');
        $this->db->where('qr.question_id', (int) $question_id);
        $this->db->where('qr.response_number IS NOT NULL', NULL, FALSE);
        $this->db->where('fr.completed_at IS NOT NULL', NULL, FALSE);
        $this->_aplicar_periodo($filtros);

        $row = $this->db->get()->row();

        if (!$row || (int) $row->total === 0) {
            return array('total' => 0, 'linhas' => array(), 'resumo' => array());
        }

        return array(
            'total'  => (int) $row->total,
            'linhas' => array(),
            'resumo' => array(
                'media'  => round((float) $row->media, 2),
                'minimo' => (float) $row->minimo,
                'maximo' => (float) $row->maximo,
            ),
        );
    }

    /**
     * Período opcional (date_from / date_to, inclusivos) sobre a data de
     * conclusão da entrevista. Sem filtros, nada muda.
     */
    private function _aplicar_periodo($filtros) {
        if (!empty($filtros['date_from'])) {
            $this->db->where('fr.completed_at >=', date('Y-m-d', strtotime($filtros['date_from'])));
        }
        if (!empty($filtros['date_to'])) {
            $this->db->where('fr.completed_at <', date('Y-m-d', strtotime($filtros['date_to'] . ' +1 day')));
        }
    }

    /**
     * Chave de comparação: minúsculas, sem acento e só letras e números.
     * "Muito satisfeito(a)", "muito_satisfeito(a)" e "muito_satisfeitoa"
     * viram a mesma chave.
     */
    private function _normalizar($texto) {
        $texto = mb_strtolower(trim((string) $texto), 'UTF-8');
        $texto = strtr($texto, array(
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ));
        return preg_replace('/[^a-z0-9]/', '', $texto);
    }

    /**
     * Valor que não casou com nenhuma opção, em forma legível:
     * "nao_sei_responder" vira "Nao sei responder".
     */
    private function _legivel($valor) {
        $texto = trim(str_replace('_', ' ', (string) $valor));
        return $texto === '' ? $texto : mb_strtoupper(mb_substr($texto, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($texto, 1, NULL, 'UTF-8');
    }

    /**
     * Converte linhas "rotulo/total" acrescentando o percentual.
     */
    private function _to_label_rows($rows) {
        $total_geral = 0;
        foreach ($rows as $r) {
            $total_geral += (int) $r->total;
        }

        $out = array();
        foreach ($rows as $r) {
            $out[] = array(
                'rotulo'     => $r->rotulo,
                'total'      => (int) $r->total,
                'percentual' => $total_geral > 0
                                ? round(((int) $r->total / $total_geral) * 100, 1)
                                : 0,
            );
        }

        return $out;
    }
}
