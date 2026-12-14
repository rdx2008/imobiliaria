<!DOCTYPE html>
<html lang="pt-BR" class="h-100">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <link rel="shortcut icon" type="image/png" href="{{ asset('omah/images/favicon.png') }}">
    <link rel="stylesheet" href="{{ asset('omah/vendor/bootstrap-select/dist/css/bootstrap-select.min.css') }}">
    <link rel="stylesheet" href="{{ asset('omah/css/style.css') }}">
</head>
<body class="vh-100">
    <div class="fix-wrapper">
        <div class="container">
            <div class="row justify-content-center">
                <div class="@yield('width', 'col-lg-5 col-md-6')">
                    <div class="card mb-0 h-auto">
                        <div class="card-body">
                            <div class="text-center mb-3">
                                <img class="logo-auth" src="{{ asset('omah/images/logo-full.png') }}" alt="{{ config('app.name') }}">
                            </div>
                            <h4 class="text-center mb-4">@yield('title')</h4>

                            @include('partials.flash')

                            @yield('content')
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="{{ asset('omah/vendor/global/global.min.js') }}"></script>
    <script src="{{ asset('omah/vendor/bootstrap-select/dist/js/bootstrap-select.min.js') }}"></script>
    <script src="{{ asset('omah/js/custom.min.js') }}"></script>
    <script src="{{ asset('js/app-ui.js') }}"></script>
</body>
</html>
