<?php

namespace Tests\Feature\Ops;

use App\Http\Middleware\LogSlowRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Tests\TestCase;

class SlowRequestsTest extends TestCase
{
    private function hit(string $path): void
    {
        $request = Request::create('/'.$path);
        $route = (new Route('GET', '_slow/{id}', fn () => 'ok'))->name('test.slow');
        $request->setRouteResolver(fn () => $route->bind($request));
        (new LogSlowRequests)->handle($request, fn () => response('ok'));
    }

    public function test_a_slow_request_is_logged_with_masked_path_and_no_values(): void
    {
        config(['logging.slow_ms' => 0]);
        $f = storage_path('logs/slow-'.now()->format('Y-m-d').'.log');
        @unlink($f);

        $this->hit('_slow/12345');

        $log = (string) @file_get_contents($f);
        $this->assertStringContainsString('"route":"test.slow"', $log);
        $this->assertStringContainsString('"path":"_slow/#"', $log);
        $this->assertStringNotContainsString('12345', $log);
        $this->assertSame("select * from users where phone = '?'", LogSlowRequests::mask("select * from users where phone = '01712345678'"));
        @unlink($f);
    }

    public function test_a_fast_request_is_not_logged(): void
    {
        $f = storage_path('logs/slow-'.now()->format('Y-m-d').'.log');
        @unlink($f);

        $this->hit('_slow/1');

        $this->assertFileDoesNotExist($f);
    }

    public function test_the_ops_command_summarises_the_log(): void
    {
        $f = storage_path('logs/slow-'.now()->format('Y-m-d').'.log');
        @mkdir(dirname($f), 0777, true);
        file_put_contents($f, '['.now()->toDateTimeString().'] testing.WARNING: slow {"ms":3100,"route":"filament.admin.resources.messenger.index","path":"admin/messenger","method":"GET","livewire":null,"status":200,"queries":120,"db_ms":2500,"top":[[900,"select ?"]],"mem_mb":40,"role":"admin"}'."\n");

        $this->artisan('ops:slow-requests')->expectsOutputToContain('filament.admin.resources.messenger.index')->assertSuccessful();
        @unlink($f);
    }
}
