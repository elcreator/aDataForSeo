<?php

namespace Seiger\sTask\Models {
    // The suite's CMS has no sTask: just enough of it to run the worker.
    if (!class_exists(sTaskModel::class)) {
        define('ADFS_FAKE_STASK', true);

        class sTaskModel
        {
            public const TASK_STATUS_RUNNING = 30;
            public const TASK_STATUS_FINISHED = 50;

            /** @var self[] */
            public static array $created = [];

            public array $values = ['progress' => 0];

            public function update(array $values): bool
            {
                $this->values = $values + $this->values;

                return true;
            }

            public function getKey(): int
            {
                return 1;
            }

            public function __get(string $name): mixed
            {
                return $this->values[$name] ?? null;
            }
        }
    }
}

namespace Seiger\sTask\Workers {
    use Seiger\sTask\Models\sTaskModel;

    if (!class_exists(BaseWorker::class)) {
        abstract class BaseWorker
        {
            public function createTask(string $action, ?array $options = null): sTaskModel
            {
                $task = new sTaskModel();
                $task->update(['meta' => $options]);

                return sTaskModel::$created[] = $task;
            }

            protected function pushProgress(sTaskModel $task, array $delta = []): void
            {
            }

            /** As sTask 2 does it: `progress` is left alone. */
            protected function markFinished(sTaskModel $task, ?string $result = null, ?string $message = null): void
            {
                $task->update(['status' => sTaskModel::TASK_STATUS_FINISHED, 'message' => $message, 'result' => $result]);
            }
        }
    }
}

namespace {
    use Carbon\Carbon;
    use Elcreator\aDataForSeo\Engine\Planner;
    use Elcreator\aDataForSeo\Engine\Plans\Plan;
    use Elcreator\aDataForSeo\Models\Job;
    use Elcreator\aDataForSeo\Models\Step;
    use Elcreator\aDataForSeo\Support\Keys;
    use Elcreator\aDataForSeo\Workers\JobWorker;
    use Illuminate\Support\Facades\Schema;
    use Seiger\sTask\Models\sTaskModel;

    /**
     * sTask's list shows one row per slice; a finished row must not read "0%".
     */

    beforeEach(function () {
        if (!defined('ADFS_FAKE_STASK')) {
            $this->markTestSkipped('The real sTask is installed.');
        }

        adfsReset();
        sTaskModel::$created = [];

        foreach (['s_tasks', 's_workers'] as $table) {
            Schema::create($table, static fn ($t) => $t->increments('id'));
        }
    });

    afterEach(function () {
        Schema::dropIfExists('s_tasks');
        Schema::dropIfExists('s_workers');
    });

    it('finishes a slice that waits at 100% and queues the next check for later', function () {
        Carbon::setTestNow('2026-12-17 02:50:00');
        $job = adfsWaitingJob();

        $task = new sTaskModel();
        (new JobWorker())->taskMake($task, ['job_uuid' => $job->uuid]);

        expect($job->refresh()->status)->toBe(Job::WAITING)
            ->and($task->status)->toBe(sTaskModel::TASK_STATUS_FINISHED)
            ->and($task->progress)->toBe(100)
            ->and($task->message)->toBe('The result is not ready yet. Next check at 02:52.')
            ->and(sTaskModel::$created)->toHaveCount(1)
            ->and(sTaskModel::$created[0]->progress)->toBe(0)
            ->and(sTaskModel::$created[0]->start_at->format('H:i'))->toBe('02:52');

        Carbon::setTestNow();
    });

    /** A job whose only open step is checked again in two minutes. */
    function adfsWaitingJob(): Job
    {
        adfsAdmin(1);
        Keys::save('site', null, 'login@example.test', 'secret', 'prod');
        $job = adfsJob(adfsProject(), 1, 'custom');
        Planner::persist($job, Plan::serp('s', [['keyword' => 'byty atlantida', 'location_code' => 2203, 'language_code' => 'cs', 'depth' => 10]]), null);
        Step::query()->where('job_id', $job->id)->update(['next_check_at' => Carbon::now()->addMinutes(2)]);

        return $job;
    }
}
