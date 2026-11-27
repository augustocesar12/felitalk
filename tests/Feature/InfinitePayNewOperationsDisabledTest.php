<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Mobile\MobileSchedulingController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class InfinitePayNewOperationsDisabledTest extends TestCase
{
    public function test_disabled_new_operations_fail_before_remote_calls(): void
    {
        config(['mobile.infinitepay_new_operations_enabled' => false]);
        Http::preventStrayRequests();
        foreach (['startInfiniteTapPoc', 'startInfiniteCheckoutPoc'] as $method) {
            try {
                app(MobileSchedulingController::class)->$method(Request::create('/', 'POST'), '42');
                $this->fail('Deveria bloquear');
            } catch (HttpException $e) {
                $this->assertSame(404, $e->getStatusCode());
            }
        }
        Http::assertNothingSent();
    }
}
