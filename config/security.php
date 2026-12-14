<?php

return [

    // Papéis obrigados a usar verificação em duas etapas (S-13). Super admin sempre.
    // Lista separada por vírgula; vazio desliga a obrigação (só para desenvolvimento).
    'mfa_required_roles' => array_values(array_filter(array_map('trim', explode(',', (string) env('MFA_REQUIRED_ROLES', 'owner,manager'))))),

    // Minutos que o usuário tem para digitar o código depois da senha.
    'mfa_challenge_minutes' => 10,

];
