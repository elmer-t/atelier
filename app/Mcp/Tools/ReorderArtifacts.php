<?php

namespace App\Mcp\Tools;

use App\Mcp\AgentAbilities;
use App\Models\Artifact;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Reorder the artifacts within a project by supplying their ids in the desired order. Artifacts left out follow in the order they had.')]
class ReorderArtifacts extends AgentTool
{
    protected function requiredAbility(): string
    {
        return AgentAbilities::ARTIFACT_WRITE;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->integer()->description('The project id.')->required(),
            'order' => $schema->array()->description('Artifact ids in the desired order.')->required(),
        ];
    }

    protected function perform(Request $request, User $agent): Response
    {
        $request->validate([
            'order' => 'required|array|min:1',
            'order.*' => 'integer',
        ]);

        $project = $this->project($request);

        if ($project === null) {
            return Response::error('Project not found.');
        }

        /** @var list<int> $order */
        $order = array_map('intval', (array) $request->get('order'));
        $artifacts = $project->artifacts()->orderBy('id')->get();
        $sharedIds = $artifacts->reject->isCreatorOnly()->modelKeys();

        if (array_diff($order, $sharedIds) !== []) {
            return Response::error('The order must reference only artifacts in this project.');
        }

        $newOrder = array_values(array_unique([...$order, ...$sharedIds]));

        DB::transaction(fn () => $this->place($artifacts, $newOrder));

        return Response::json(['order' => $newOrder]);
    }

    /**
     * Number every artifact in the project from 1. A Creator only file, which the Agent
     * cannot see and so did not name, keeps its place among them; the rest fill the other
     * places in the new order.
     *
     * @param  Collection<int, Artifact>  $artifacts
     * @param  list<int>  $newOrder
     */
    private function place(Collection $artifacts, array $newOrder): void
    {
        foreach ($artifacts->values() as $index => $artifact) {
            $id = $artifact->isCreatorOnly() ? $artifact->id : array_shift($newOrder);

            Artifact::query()->whereKey($id)->update(['sort_order' => $index + 1]);
        }
    }
}
