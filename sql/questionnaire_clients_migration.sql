-- Acesso do cliente por questionário (pedido da equipe em 07/12/2026).
-- O cliente vê os resultados dos questionários ligados a ele aqui e, como
-- antes, os dos projetos ligados a ele em project_clients. Idempotente.
--
-- Rodar: sudo -u postgres psql -d <banco> -v ON_ERROR_STOP=1 -f questionnaire_clients_migration.sql
--        (com SET ROLE para o dono do banco, se as tabelas forem dele)

BEGIN;

CREATE TABLE IF NOT EXISTS questionnaire_clients (
    id SERIAL PRIMARY KEY,
    questionnaire_id INTEGER NOT NULL REFERENCES questionnaires(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (questionnaire_id, user_id)
);

CREATE INDEX IF NOT EXISTS idx_questionnaire_clients_user ON questionnaire_clients (user_id);

COMMIT;
