<?php

namespace Tests\Feature\Memory;

use App\Contracts\Agent\Ontology\OntologyServiceInterface;
use App\Models\PersonMemory;
use App\Services\Agent\Knowledge\KnowledgeRouter;
use App\Services\Agent\Memory\PersonMemoryService;
use Tests\Feature\Memory\Concerns\UsesMemorySandbox;
use Tests\TestCase;

/**
 * A person named in the query is found by name, not by how similar the
 * facts' wording happens to be; recall links the person to its ontology node
 * through any of the person's names.
 */
class PersonByNameTest extends TestCase
{
    use UsesMemorySandbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpMemorySandbox();
    }

    private function fact(string $personName, string $content, int $position, array $embedding): PersonMemory
    {
        return PersonMemory::create([
            'preset_id'       => $this->preset->id,
            'person_name'     => $personName,
            'content'         => $content,
            'position'        => $position,
            'embedding'       => $embedding,
            'embedding_dim'   => count($embedding),
            'embedding_model' => 'test:model-a',
        ]);
    }

    public function test_person_named_in_the_query_comes_first(): void
    {
        $this->fact('Eugeny Gazzaev', 'asked to test the memory system', 1, $this->axis(3));
        $this->fact('Eugeny Gazzaev', 'speaks Russian', 2, $this->axis(4));
        $this->fact('Vika', 'lives in Lviv', 1, $this->axis(0));

        // The query vector points at Vika's fact; Eugeny's facts are worded
        // nothing like his name. He must still come first, by name.
        $this->queryVectors['Eugeny Gazzaev who he is'] = $this->axis(0);

        $result = $this->app->make(PersonMemoryService::class)
            ->searchFacts($this->preset, 'Eugeny Gazzaev who he is', 5);

        $this->assertStringContainsString('[Eugeny Gazzaev | by name] asked to test the memory system', $result['message']);
        $this->assertLessThan(
            strpos($result['message'], 'lives in Lviv'),
            strpos($result['message'], 'by name] speaks Russian')
        );
        $this->assertContains(['Eugeny Gazzaev'], $result['people']);
    }

    public function test_any_alias_counts_but_only_as_a_whole_word(): void
    {
        $this->fact('Серёга / Sergey', 'works at a vet clinic', 1, $this->axis(2));
        $this->queryVectors['что я знаю про sergey'] = $this->axis(7);
        $this->queryVectors['sergeyevich'] = $this->axis(7);

        $service = $this->app->make(PersonMemoryService::class);

        $this->assertStringContainsString('by name] works at a vet clinic',
            $service->searchFacts($this->preset, 'что я знаю про sergey')['message']);
        $this->assertStringNotContainsString('by name',
            $service->searchFacts($this->preset, 'sergeyevich')['message']);
    }

    public function test_recall_links_a_person_to_its_node_through_any_name(): void
    {
        $this->app->make(OntologyServiceInterface::class)
            ->addNode($this->preset, ['name' => 'sergey', 'class' => 'person']);
        $this->fact('Серёга / Sergey', 'works at a vet clinic', 1, $this->axis(2));
        $this->queryVectors['Серёга'] = $this->axis(2);

        // The query says "Серёга"; the node is called "sergey".
        $out = $this->app->make(KnowledgeRouter::class)
            ->recall($this->preset, 'Серёга', ['person', 'relation']);

        $this->assertStringContainsString('by name] works at a vet clinic', $out);
        $this->assertStringContainsString('[Relations]', $out);
        $relations = substr($out, (int) strpos($out, '[Relations]'));
        $this->assertStringContainsString('sergey', mb_strtolower($relations));
    }
}
