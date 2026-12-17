<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Reset for every request and queue job.
        $this->app->scoped(\App\Support\ServiceCatalog::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Each request reads service settings afresh, also where one application instance serves several requests.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Routing\Events\RouteMatched::class, fn () => \App\Support\ServiceCatalog::flush());
        \Illuminate\Support\Facades\Queue::looping(function(){
            try { \Illuminate\Support\Facades\Cache::put('system:worker-heartbeat',now()->toIso8601String(),600); }
            catch (\Throwable $e) { report($e); }
        });
        // Queued mail jobs (verification codes, tickets, documents, outbox delivery) report failures
        // to stderr with the job class and exception class only, so they are visible in host logs.
        \Illuminate\Support\Facades\Queue::exceptionOccurred(function(\Illuminate\Queue\Events\JobExceptionOccurred $event){
            // Every App\Jobs class delivers mail. Under the sync driver the queue name reads "sync", so match the class.
            $job=$event->job->resolveName();if(!str_starts_with($job,'App\\Jobs\\'))return;
            \App\Support\MailDiagnostics::failure('queue',['job'=>$job,'queue'=>$event->job->getQueue(),'attempts'=>$event->job->attempts()],$event->exception);
        });
    }
}
