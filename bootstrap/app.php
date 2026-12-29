<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Money forms carry a one-time code: a form that was already saved is not saved again.
        $middleware->alias(['once' => \App\Http\Middleware\SaveFormOnce::class]);
        // ...checked before the receipt/invoice is looked up, so a repeat "void" says "already saved", not "not found".
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\SaveFormOnce::class,
        );
        // Every web page needs a signed-in user unless config('access.public') lists it. Runs before
        // records are looked up, so a stranger cannot tell which ids exist.
        $middleware->appendToGroup('web', \App\Http\Middleware\RequireLogin::class);
        $middleware->prependToPriorityList(
            before: \App\Http\Middleware\SaveFormOnce::class,
            prepend: \App\Http\Middleware\RequireLogin::class,
        );
        // Subscription more than 30 days overdue: read-only (GET only). See docs/subscription.md.
        $middleware->appendToGroup('web', \App\Http\Middleware\ReadOnlyWhenUnpaid::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\ReadOnlyWhenUnpaid::class);
        // Module permissions (config/modules.php, config/access.php). Default "log": nobody is
        // refused yet, would-be refusals are recorded. See docs/access-control.md.
        $middleware->appendToGroup('web', \App\Http\Middleware\CheckModulePermission::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\CheckModulePermission::class);
        // A new company's install: no employees, invoices or receipts until its document
        // prefixes are saved (config/company.php, docs/company-setup.md).
        $middleware->appendToGroup('web', \App\Http\Middleware\RequireCompanySetup::class);
        // Hubtel posts payment results from its own servers, without our CSRF token.
        $middleware->validateCsrfTokens(except: ['billing/hubtel/callback']);
        // $middleware->redirectUsersTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A mistyped month or date ("20278-01") goes back to the form with a message; it is not a
        // server error and is not logged as one (App\Support\BadDateInput).
        $exceptions->dontReportWhen(fn (\Throwable $e) => \App\Support\BadDateInput::find($e, request()) !== null);
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            $value = \App\Support\BadDateInput::find($e, $request);

            return $value === null ? null : \App\Support\BadDateInput::response($value, $request);
        });
    })->create();
