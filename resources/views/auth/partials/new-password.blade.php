<div class="form-group mb-3">
    <label class="form-label" for="password">{{ $label ?? 'Nova senha' }}</label>
    <input type="password" class="form-control" id="password" name="password" required minlength="12" maxlength="128" autocomplete="new-password">
    <small class="form-text text-muted">Mínimo de 12 caracteres, com letras maiúsculas, minúsculas e números.</small>
</div>
<div class="form-group mb-4">
    <label class="form-label" for="password_confirmation">Confirme a senha</label>
    <input type="password" class="form-control" id="password_confirmation" name="password_confirmation" required minlength="12" maxlength="128" autocomplete="new-password">
</div>
