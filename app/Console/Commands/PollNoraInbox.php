<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsPollLoop;
use App\Services\Lumen\GraphMailbox;
use App\Services\Lumen\NoraInboxReader;
use App\Services\Lumen\NoraStatusScheduler;
use Illuminate\Console\Command;
use Throwable;

class PollNoraInbox extends Command
{
    use RunsPollLoop;

    protected $signature = 'nora:inbox {--once : Read the inbox once and exit} {--check : Sign in to Graph and read the inbox without storing anything}';

    protected $description = 'Read Lumen NORA replies from the NOC mailbox (Microsoft Graph), record their ticket numbers, and send due automatic status requests.';

    public function handle(GraphMailbox $mailbox, NoraInboxReader $reader, NoraStatusScheduler $status): int
    {
        if ($this->option('check')) {
            return $this->check($mailbox);
        }
        if ($this->option('once')) {
            $this->info('Stored '.$reader->poll().' replies.');

            return self::SUCCESS;
        }

        $this->pollForever('nora-inbox', max(30, (int) config('nora.poll_seconds')), function () use ($reader, $status) {
            // Idle until the mailbox is configured and NORA is switched on, so the loop
            // can ship (and stay healthy) before the credentials are in place.
            if (config('nora.enabled') && GraphMailbox::configured()) {
                $reader->poll();
                $status->run();
            }
        });

        return self::SUCCESS;
    }

    private function check(GraphMailbox $mailbox): int
    {
        if (! GraphMailbox::configured()) {
            $this->error('Not configured: set NORA_GRAPH_TENANT_ID, NORA_GRAPH_CLIENT_ID, NORA_GRAPH_CLIENT_SECRET and NORA_FROM_ADDRESS.');

            return self::FAILURE;
        }
        try {
            $n = count($mailbox->inboxSince(now()->subDays(7)));
            $this->info('Graph OK: '.config('nora.from_address').' readable, '.$n.' inbox messages in the last 7 days.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
