<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ProductionUrlSchemeTest extends TestCase
{
    public function test_https_production_origin_keeps_admissions_routes_and_redirects_secure_behind_http_proxy(): void
    {
        $host = 'https://multi-branch-edu-erp-se.fly.dev';
        config(['app.url' => $host]);
        $this->app->detectEnvironment(fn () => 'production');
        (new AppServiceProvider($this->app))->boot();
        $request = Request::create('http://multi-branch-edu-erp-se.fly.dev/admin/admissions', 'GET', [], [], [], ['HTTP_X_FORWARDED_PROTO' => 'https']);
        $this->assertSame('http', $request->getScheme());
        URL::setRequest($request);

        $this->assertSame($host.'/admin/admissions', route('admin.admissions.store'));
        $this->assertSame($host.'/admin/admissions/guardian-search', route('admin.admissions.search'));
        $this->assertSame($host.'/admin/admissions/sibling-preview', route('admin.admissions.siblings'));
        $this->assertSame($host.'/admin/login', redirect('/admin/login')->getTargetUrl());
    }

    public function test_local_http_workflow_is_not_forced_to_https(): void
    {
        config(['app.url' => 'https://multi-branch-edu-erp-se.fly.dev']);
        $this->app->detectEnvironment(fn () => 'local');
        (new AppServiceProvider($this->app))->boot();
        URL::setRequest(Request::create('http://localhost/admin/admissions'));

        $this->assertSame('http://localhost/admin/admissions', route('admin.admissions.store'));
    }
}
