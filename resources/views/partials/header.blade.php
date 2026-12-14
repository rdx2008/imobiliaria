<div class="header">
    <div class="header-content">
        <nav class="navbar navbar-expand">
            <div class="collapse navbar-collapse justify-content-between">
                <div class="header-left">
                    <div class="dashboard_bar">{{ $currentTenant->name }}</div>
                </div>

                <ul class="navbar-nav header-right">
                    @if ($otherTenants->isNotEmpty())
                        <li class="nav-item dropdown notification_dropdown">
                            <a class="nav-link" href="#" role="button" data-bs-toggle="dropdown" aria-label="Trocar de imobiliária">
                                <i class="flaticon-381-home-2"></i>
                            </a>
                            <div class="dropdown-menu dropdown-menu-end p-2">
                                <h6 class="dropdown-header">Trocar de imobiliária</h6>
                                @foreach ($otherTenants as $membership)
                                    <form method="POST" action="{{ route('app.tenants.switch', $membership->tenant) }}">
                                        @csrf
                                        <button type="submit" class="dropdown-item">{{ $membership->tenant->name }}</button>
                                    </form>
                                @endforeach
                            </div>
                        </li>
                    @endif

                    <li class="nav-item dropdown notification_dropdown">
                        <a class="nav-link position-relative" href="#" role="button" data-bs-toggle="dropdown" aria-label="Avisos{{ $unreadAlerts ? ' ('.$unreadAlerts.' não lidos)' : '' }}">
                            <i class="flaticon-381-notification"></i>
                            @if ($unreadAlerts)
                                <span class="badge light text-white bg-danger rounded-circle alert-count">{{ $unreadAlerts > 9 ? '9+' : $unreadAlerts }}</span>
                            @endif
                        </a>
                        <div class="dropdown-menu dropdown-menu-end p-2 alert-menu">
                            <h6 class="dropdown-header">Avisos</h6>
                            @forelse ($alerts as $alert)
                                <a class="dropdown-item text-wrap @if (! $alert->read_at) font-w600 @endif" href="{{ $alert->lead ? route('app.leads.show', $alert->lead) : '#' }}">
                                    {{ $alert->title }}
                                    <span class="d-block fs-12 text-muted font-w400">{{ $alert->created_at->diffForHumans() }}</span>
                                </a>
                            @empty
                                <span class="dropdown-item-text text-muted fs-13">Nenhum aviso.</span>
                            @endforelse
                            @if ($unreadAlerts)
                                <form method="POST" action="{{ route('app.alerts.read') }}" class="border-top mt-1 pt-1">
                                    @csrf
                                    <button type="submit" class="dropdown-item fs-13">Marcar todos como lidos</button>
                                </form>
                            @endif
                        </div>
                    </li>

                    <li class="nav-item dropdown header-profile">
                        <a class="nav-link" href="#" role="button" data-bs-toggle="dropdown">
                            <div class="header-info">
                                <span class="text-black">{{ auth()->user()->name }}</span>
                                <p class="fs-12 mb-0">{{ $currentMembership->role->label() }}</p>
                            </div>
                            <img src="{{ asset('omah/images/avatar/1.png') }}" width="20" alt="">
                        </a>
                        <div class="dropdown-menu dropdown-menu-end">
                            <a href="{{ route('app.profile.edit') }}" class="dropdown-item ai-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" class="text-primary" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                                <span class="ms-2">Meu perfil</span>
                            </a>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="dropdown-item ai-icon">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="text-danger" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line></svg>
                                    <span class="ms-2">Sair</span>
                                </button>
                            </form>
                        </div>
                    </li>
                </ul>
            </div>
        </nav>
    </div>
</div>
