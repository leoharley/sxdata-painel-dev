<?php
/**
 * Campos "Clientes com acesso aos resultados", dentro do formulário de
 * configurações do questionário. Espera $acesso_clientes (lista de clientes)
 * e $acesso_selecionados (IDs ligados ao questionário).
 */
if (!isset($acesso_clientes)) { return; }
$sel = array_map('intval', $acesso_selecionados ?? []);
?>
<input type="hidden" name="acesso_clientes" value="1">
<div class="mb-1 small">Clientes com acesso aos resultados</div>
<?php if (!$acesso_clientes): ?>
    <div class="small text-muted mb-2">Nenhum usuário cliente cadastrado.</div>
<?php else: ?>
    <div class="border rounded p-2 mb-1" style="max-height: 160px; overflow: auto;">
        <?php foreach ($acesso_clientes as $c): ?>
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="client_ids[]" value="<?= (int) $c->id ?>" id="cli<?= (int) $c->id ?>"
                <?= in_array((int) $c->id, $sel, TRUE) ? 'checked' : '' ?>>
            <label class="form-check-label small" for="cli<?= (int) $c->id ?>"><?= html_escape($c->full_name ?: $c->username) ?></label>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="small text-muted mb-2">O cliente marcado vê os resultados deste questionário no painel dele. Clientes do projeto continuam vendo todos os questionários do projeto.</div>
<?php endif; ?>
