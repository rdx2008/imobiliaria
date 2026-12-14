<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Painel') · {{ config('app.name') }}</title>
    <link rel="shortcut icon" type="image/png" href="{{ asset('omah/images/favicon.png') }}">
    @stack('css')
    <link rel="stylesheet" href="{{ asset('omah/vendor/bootstrap-select/dist/css/bootstrap-select.min.css') }}">
    <link rel="stylesheet" href="{{ asset('omah/css/style.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
    <div id="preloader">
        <div class="sk-three-bounce">
            <div class="sk-child sk-bounce1"></div>
            <div class="sk-child sk-bounce2"></div>
            <div class="sk-child sk-bounce3"></div>
        </div>
    </div>

    <div id="main-wrapper">
        @include('partials.nav-header')
        @include('partials.header')
        @include('partials.sidebar')

        <div class="content-body">
            <div class="container-fluid">
                <div class="form-head d-md-flex mb-sm-4 mb-3 align-items-start">
                    <div class="me-auto d-lg-block d-block">
                        <h2 class="text-black font-w600">@yield('title', 'Painel')</h2>
                        @hasSection('subtitle')
                            <p class="mb-0">@yield('subtitle')</p>
                        @endif
                    </div>
                    @yield('actions')
                </div>

                @include('partials.flash')

                @yield('content')
            </div>
        </div>

        <div class="footer">
            <div class="copyright">
                <p>{{ config('app.name') }} · {{ now()->year }}</p>
            </div>
        </div>
    </div>

    <script src="{{ asset('omah/vendor/global/global.min.js') }}"></script>
    <script src="{{ asset('omah/vendor/bootstrap-select/dist/js/bootstrap-select.min.js') }}"></script>
    @stack('js')
    <script src="{{ asset('omah/js/custom.min.js') }}"></script>
    <script src="{{ asset('omah/js/deznav-init.js') }}"></script>
    <script src="{{ asset('js/app-ui.js') }}"></script>
</body>
</html>
