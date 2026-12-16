@php($canManageTeam = $currentMembership->hasRole(\App\Enums\Role::Owner, \App\Enums\Role::Manager))
@php($canUseCrm = ! $currentMembership->hasRole(\App\Enums\Role::Finance))
<div class="deznav">
    <div class="deznav-scroll">
        <ul class="metismenu" id="menu">
            <li class="{{ request()->routeIs('app.dashboard') ? 'mm-active' : '' }}">
                <a class="ai-icon" href="{{ route('app.dashboard') }}">
                    <i class="flaticon-dashboard-1"></i>
                    <span class="nav-text">Painel</span>
                </a>
            </li>
            @if ($canUseCrm)
                <li class="{{ request()->routeIs('app.leads.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.leads.index') }}">
                        <i class="flaticon-381-funnel"></i>
                        <span class="nav-text">Funil</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.inbox.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.inbox.index') }}">
                        <i class="flaticon-381-smartphone-2"></i>
                        <span class="nav-text">Conversas</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.agenda.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.agenda.index') }}">
                        <i class="flaticon-381-calendar-1"></i>
                        <span class="nav-text">Agenda</span>
                    </a>
                </li>
            @endif
            <li class="{{ request()->routeIs('app.properties.*') ? 'mm-active' : '' }}">
                <a class="ai-icon" href="{{ route('app.properties.index') }}">
                    <i class="flaticon-381-home-2"></i>
                    <span class="nav-text">Imóveis</span>
                </a>
            </li>
            <li class="{{ request()->routeIs('app.people.*') ? 'mm-active' : '' }}">
                <a class="ai-icon" href="{{ route('app.people.index') }}">
                    <i class="flaticon-381-id-card-4"></i>
                    <span class="nav-text">Pessoas</span>
                </a>
            </li>
            @if ($currentMembership->hasRole(\App\Enums\Role::Owner, \App\Enums\Role::Manager, \App\Enums\Role::Finance))
                <li class="{{ request()->routeIs('app.deals.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.deals.index') }}">
                        <i class="flaticon-381-price-tag"></i>
                        <span class="nav-text">Negócios</span>
                    </a>
                </li>
            @endif
            <li class="{{ request()->routeIs('app.commissions.*') ? 'mm-active' : '' }}">
                <a class="ai-icon" href="{{ route('app.commissions.mine') }}">
                    <i class="flaticon-381-percentage"></i>
                    <span class="nav-text">Minhas comissões</span>
                </a>
            </li>
            @if ($canManageTeam)
                <li class="{{ request()->routeIs('app.management.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.management.dashboard') }}">
                        <i class="flaticon-381-television"></i>
                        <span class="nav-text">Painel do gestor</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.reports.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.reports.index') }}">
                        <i class="flaticon-381-diploma"></i>
                        <span class="nav-text">Relatórios</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.pipelines.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.pipelines.index') }}">
                        <i class="flaticon-381-layer-1"></i>
                        <span class="nav-text">Funis e etapas</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.commission.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.commission.edit') }}">
                        <i class="flaticon-381-percentage"></i>
                        <span class="nav-text">Divisão de comissão</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.distribution.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.distribution.index') }}">
                        <i class="flaticon-381-repeat-1"></i>
                        <span class="nav-text">Roleta de leads</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.settings.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.settings.ai') }}">
                        <i class="flaticon-381-settings-2"></i>
                        <span class="nav-text">IA e WhatsApp</span>
                    </a>
                </li>
                <li class="{{ request()->routeIs('app.team.*') ? 'mm-active' : '' }}">
                    <a class="ai-icon" href="{{ route('app.team.index') }}">
                        <i class="flaticon-381-user-7"></i>
                        <span class="nav-text">Equipe</span>
                    </a>
                </li>
            @endif
            <li class="{{ request()->routeIs('app.profile.*') ? 'mm-active' : '' }}">
                <a class="ai-icon" href="{{ route('app.profile.edit') }}">
                    <i class="flaticon-381-lock-2"></i>
                    <span class="nav-text">Perfil e segurança</span>
                </a>
            </li>
        </ul>
    </div>
</div>
