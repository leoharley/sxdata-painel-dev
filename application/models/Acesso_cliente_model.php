<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * O que cada cliente pode ver no painel dele.
 *
 * O cliente vê os questionários ligados a ele diretamente
 * (questionnaire_clients, escolhidos no editor do questionário) e todos os
 * questionários dos projetos ligados a ele (project_clients), como antes.
 */
class Acesso_cliente_model extends CI_Model {

    /** A tabela nova existe? (antes da migração, só vale o acesso por projeto) */
    public function disponivel() {
        static $ok = NULL;
        if ($ok === NULL) {
            $ok = $this->db->table_exists('questionnaire_clients');
        }
        return $ok;
    }

    /** IDs dos questionários que o cliente pode ver. */
    public function questionarios_do_cliente($user_id) {
        $ids = array_column($this->db->query(
            'SELECT q.id FROM questionnaires q JOIN project_clients pc ON pc.project_id = q.project_id WHERE pc.user_id = ?',
            [(int) $user_id])->result_array(), 'id');
        if ($this->disponivel()) {
            $ids = array_merge($ids, array_column($this->db->select('questionnaire_id AS id')
                ->get_where('questionnaire_clients', ['user_id' => (int) $user_id])->result_array(), 'id'));
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** IDs dos questionários que algum cliente vê (para a equipe conferir o painel do cliente). */
    public function questionarios_liberados() {
        $ids = array_column($this->db->query('SELECT id FROM questionnaires WHERE project_id IS NOT NULL')->result_array(), 'id');
        if ($this->disponivel()) {
            $ids = array_merge($ids, array_column($this->db->query('SELECT DISTINCT questionnaire_id AS id FROM questionnaire_clients')->result_array(), 'id'));
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Clientes ativos, para a lista de escolha no editor. */
    public function clientes() {
        return $this->db->select('id, full_name, username')->where('role', 'cliente')->where('is_active', TRUE)
            ->order_by('full_name', 'ASC')->get('users')->result();
    }

    /** IDs dos clientes ligados diretamente ao questionário. */
    public function clientes_do_questionario($qid) {
        if (!$this->disponivel()) {
            return [];
        }
        return array_map('intval', array_column($this->db->select('user_id')
            ->get_where('questionnaire_clients', ['questionnaire_id' => (int) $qid])->result_array(), 'user_id'));
    }

    /**
     * Troca os clientes ligados ao questionário. Só aceita usuários com
     * papel cliente. Devolve [antes, depois] (IDs) para a auditoria.
     */
    public function salvar_clientes($qid, array $ids) {
        if (!$this->disponivel()) {
            return [[], []];
        }
        $antes = $this->clientes_do_questionario($qid);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids) {
            $ids = array_map('intval', array_column($this->db->select('id')->where('role', 'cliente')->where_in('id', $ids)
                ->get('users')->result_array(), 'id'));
        }
        $this->db->trans_start();
        $this->db->where('questionnaire_id', (int) $qid)->delete('questionnaire_clients');
        foreach ($ids as $uid) {
            $this->db->insert('questionnaire_clients', ['questionnaire_id' => (int) $qid, 'user_id' => $uid]);
        }
        $this->db->trans_complete();
        sort($antes);
        sort($ids);
        return [$antes, $ids];
    }

    /**
     * Grava a lista "Clientes com acesso aos resultados" enviada pelo editor
     * do questionário (campo oculto acesso_clientes = 1) e audita a mudança.
     * Sem o campo oculto, não mexe em nada.
     */
    public function salvar_do_formulario($qid, $titulo) {
        if ($this->input->post('acesso_clientes') !== '1' || !$this->disponivel()) {
            return;
        }
        list($antes, $depois) = $this->salvar_clientes($qid, (array) $this->input->post('client_ids'));
        if ($antes !== $depois) {
            auditar('editar', 'acesso_cliente', $qid, 'Clientes com acesso aos resultados de ' . $titulo,
                ['clientes' => $antes], ['clientes' => $depois]);
        }
    }
}
