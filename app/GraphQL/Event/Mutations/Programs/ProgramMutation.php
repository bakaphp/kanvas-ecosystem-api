<?php

declare(strict_types=1);

namespace App\GraphQL\Event\Mutations\Programs;

use App\GraphQL\Concerns\ResolvesActingContext;
use Kanvas\Event\Programs\Actions\CreateProgramAction;
use Kanvas\Event\Programs\Actions\UpdateProgramAction;
use Kanvas\Event\Programs\DataTransferObject\Program as ProgramData;
use Kanvas\Event\Programs\Models\Program;

class ProgramMutation
{
    use ResolvesActingContext;

    public function create(mixed $rootValue, array $request): Program
    {
        $ctx = $this->actingContext();

        return new CreateProgramAction(
            ProgramData::from($ctx->app, $ctx->user, $ctx->company, $request['input']),
        )->execute();
    }

    public function update(mixed $rootValue, array $request): Program
    {
        $program = $this->find($request);

        return new UpdateProgramAction(
            $program,
            ProgramData::forUpdate($program, $request['input']),
        )->execute();
    }

    public function delete(mixed $rootValue, array $request): bool
    {
        return (bool) $this->find($request)->delete();
    }

    protected function find(array $request): Program
    {
        $ctx = $this->actingContext();

        /** @var Program */
        return Program::getByIdFromCompanyApp((int) $request['id'], $ctx->company, $ctx->app);
    }
}
