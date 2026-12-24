<?php

namespace App\Providers;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;
use App\Contracts\Agent\AgentActionsInterface;
use App\Contracts\Agent\AgentActionsHandlerInterface;
use App\Contracts\Agent\AgentInterface;
use App\Contracts\Agent\AgentJobServiceFactoryInterface;
use App\Contracts\Agent\AgentJobServiceInterface;
use App\Contracts\Agent\AgentMessageServiceInterface;
use App\Contracts\Agent\Browser\BrowserServiceInterface;
use App\Contracts\Agent\Capabilities\CapabilityCatalogInterface;
use App\Contracts\Agent\Capabilities\CapabilityDriverFactoryInterface;
use App\Contracts\Agent\Capabilities\EmbeddingServiceInterface;
use App\Contracts\Agent\Capabilities\FrameSignatureInterface;
use App\Contracts\Agent\Capabilities\HomeServiceInterface;
use App\Contracts\Agent\Capabilities\MessengerServiceInterface;
use App\Contracts\Agent\Capabilities\SttServiceInterface;
use App\Contracts\Agent\Capabilities\TtsServiceInterface;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Contracts\Agent\Capabilities\DrawServiceInterface;
use App\Contracts\Agent\Drawing\SvgRasterizerInterface;
use App\Contracts\Agent\Cleanup\PresetCleanupFactoryInterface;
use App\Contracts\Agent\Cleanup\PresetCleanupServiceInterface;
use App\Contracts\Agent\Code\CodeServiceInterface;
use App\Contracts\Agent\Code\LspServiceInterface;
use App\Contracts\Agent\Code\ProjectAdapterRegistryInterface;
use App\Contracts\Agent\Code\WorkspaceTopologyServiceInterface;
use App\Contracts\Agent\CommandExecutorInterface;
use App\Contracts\Agent\CommandInstructionBuilderInterface;
use App\Contracts\Agent\CommandLinterInterface;
use App\Contracts\Agent\CommandParserInterface;
use App\Contracts\Agent\CommandPluginInterface;
use App\Contracts\Agent\CommandPreProcessorInterface;
use App\Contracts\Agent\CommandPreRunnerInterface;
use App\Contracts\Agent\CommandResultPoolInterface;
use App\Contracts\Agent\Compaction\CompactionServiceInterface;
use App\Contracts\Agent\Console\PluginConsoleServiceInterface;
use App\Contracts\Agent\ContextBuilder\ContextBuilderFactoryInterface;
use App\Contracts\Agent\ContextModeResolverInterface;
use App\Contracts\Agent\ContextWindow\ContextMeterInterface;
use App\Contracts\Agent\Contract\ContractMemoWriterInterface;
use App\Contracts\Agent\Contract\ContractRuntimeServiceInterface;
use App\Contracts\Agent\Contract\ContractServiceInterface;
use App\Contracts\Agent\Contract\StateVectorInterface;
use App\Contracts\Agent\Enricher\CyclePromptEnricherInterface;
use App\Contracts\Agent\Enricher\EnricherFactoryInterface;
use App\Contracts\Agent\Enricher\InnerVoiceEnricherInterface;
use App\Contracts\Agent\Enricher\PersonContextEnricherInterface;
use App\Contracts\Agent\Enricher\Rag\RagAggregatorServiceInterface;
use App\Contracts\Agent\Enricher\Rag\RagAssemblyCacheInterface;
use App\Contracts\Agent\Enricher\Rag\RagContentFormatterInterface;
use App\Contracts\Agent\Enricher\Rag\RagPipelineServiceInterface;
use App\Contracts\Agent\Enricher\Rag\RagSectionRendererRegistryInterface;
use App\Contracts\Agent\Enricher\Rag\RagSilentCacheInterface;
use App\Contracts\Agent\EnvironmentInfoServiceInterface;
use App\Contracts\Agent\Exchange\PresetExporterInterface;
use App\Contracts\Agent\Exchange\PresetImporterInterface;
use App\Contracts\Agent\Goals\GoalServiceInterface;
use App\Contracts\Agent\Heart\HeartServiceInterface;
use App\Contracts\Agent\Journal\JournalServiceInterface;
use App\Contracts\Agent\Mcp\McpClientInterface;
use App\Contracts\Agent\Mcp\McpServerRepositoryInterface;
use App\Contracts\Agent\Memory\MemoryExporterInterface;
use App\Contracts\Agent\Memory\MemoryImporterInterface;
use App\Contracts\Agent\Memory\MemoryServiceInterface;
use App\Contracts\Agent\Memory\PersonMemoryServiceInterface;
use App\Contracts\Agent\Models\EngineRegistryInterface;
use App\Contracts\Agent\Models\PresetRegistryInterface;
use App\Contracts\Agent\Models\PresetServiceInterface;
use App\Contracts\Agent\Mood\MoodInfluencerInterface;
use App\Contracts\Agent\Ontology\OntologyQueryServiceInterface;
use App\Contracts\Agent\Ontology\OntologyServiceInterface;
use App\Contracts\Agent\Orchestrator\AgentServiceInterface;
use App\Contracts\Agent\Orchestrator\AgentTaskServiceInterface;
use App\Contracts\Agent\Orchestrator\OrchestratorFactoryInterface;
use App\Contracts\Agent\Orchestrator\OrchestratorInterface;
use App\Contracts\Agent\PlaceholderServiceInterface;
use App\Contracts\Agent\PluginExecutionContextBuilderInterface;
use App\Contracts\Agent\PluginManagerFactoryInterface;
use App\Contracts\Agent\PluginManagerInterface;
use App\Contracts\Agent\PluginRegistryInterface;
use App\Contracts\Agent\Plugins\PluginMetadataServiceInterface;
use App\Contracts\Agent\Plugins\TfIdfServiceInterface;
use App\Contracts\Agent\PresetInnerVoiceConfigServiceInterface;
use App\Contracts\Agent\PresetMetadataServiceInterface;
use App\Contracts\Agent\PresetPluginDataServiceInterface;
use App\Contracts\Agent\PresetRagConfigServiceInterface;
use App\Contracts\Agent\PresetSandboxServiceInterface;
use App\Contracts\Agent\Prompt\ModePromptSwitcherInterface;
use App\Contracts\Agent\Prompt\PresetPromptServiceInterface;
use App\Contracts\Agent\PulseServiceInterface;
use App\Contracts\Agent\Search\SearchDateParserInterface;
use App\Contracts\Agent\ShortcodeManagerServiceInterface;
use App\Contracts\Agent\ShortcodeScopeResolverServiceInterface;
use App\Contracts\Agent\Skills\SkillLibraryServiceInterface;
use App\Contracts\Agent\Skills\SkillServiceInterface;
use App\Contracts\Agent\Spawn\SpawnServiceInterface;
use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Contracts\Agent\Terminal\TerminalServiceInterface;
use App\Contracts\Agent\ToolCallParserInterface;
use App\Contracts\Agent\ToolSchemaBuilderInterface;
use App\Contracts\Agent\Usage\UsageRecorderInterface;
use App\Contracts\Agent\VectorMemory\DefragServiceInterface;
use App\Contracts\Agent\VectorMemory\VectorMemoryExporterInterface;
use App\Contracts\Agent\VectorMemory\VectorMemoryFactoryInterface;
use App\Contracts\Agent\VectorMemory\VectorMemoryImporterInterface;
use App\Contracts\Agent\Wake\PresetWakerInterface;
use App\Contracts\Agent\Wake\WakeScheduleServiceInterface;
use App\Contracts\Agent\Workspace\WorkspaceServiceInterface;
use App\Contracts\Chat\PresetAccessServiceInterface;
use App\Contracts\Sandbox\SandboxManagerInterface;
use App\Contracts\Settings\OptionsServiceInterface;
use App\Services\Agent\Agent;
use App\Services\Agent\AgentActions;
use App\Services\Agent\AgentActionsHandler;
use App\Services\Agent\AgentJobService;
use App\Services\Agent\AgentJobServiceFactory;
use App\Services\Agent\AgentMessageService;
use App\Services\Agent\Browser\BrowserService;
use App\Services\Agent\Capabilities\CapabilityCatalog;
use App\Services\Agent\Capabilities\ContainerDriverFactory;
use App\Services\Agent\Capabilities\Embedding\Drivers\NovitaEmbeddingProvider;
use App\Services\Agent\Capabilities\Embedding\EmbeddingRegistry;
use App\Services\Agent\Capabilities\Embedding\EmbeddingService;
use App\Services\Agent\Capabilities\Embedding\EmbeddingTester;
use App\Services\Agent\Capabilities\Home\Alerts\BatteryDetector;
use App\Services\Agent\Capabilities\Home\Alerts\DoubtDetector;
use App\Services\Agent\Capabilities\Home\Alerts\MissingEntityDetector;
use App\Services\Agent\Capabilities\Home\Alerts\OpenTooLongDetector;
use App\Services\Agent\Capabilities\Home\Alerts\UnavailableDetector;
use App\Services\Agent\Capabilities\Home\Camera\LaravelSleeper;
use App\Services\Agent\Capabilities\Home\Camera\SleeperInterface;
use App\Services\Agent\Capabilities\Home\Drivers\HomeAssistantProvider;
use App\Services\Agent\Capabilities\Home\Events\DefaultClassifier;
use App\Services\Agent\Capabilities\Home\Events\HomeEventRouter;
use App\Services\Agent\Capabilities\Home\Events\MotionClassifier;
use App\Services\Agent\Capabilities\Home\Events\UnavailableClassifier;
use App\Services\Agent\Capabilities\Home\Events\WakeOnClassifier;
use App\Services\Agent\Capabilities\Home\Format\HomeFormatter;
use App\Services\Agent\Capabilities\Home\HomeService;
use App\Services\Agent\Capabilities\Home\Ptz\PtzResolverInterface;
use App\Services\Agent\Capabilities\Home\Ptz\ReolinkPtzResolver;
use App\Services\Agent\Capabilities\Home\Frames\GdFrameSignature;
use App\Services\Agent\Capabilities\Home\HomeRegistry;
use App\Services\Agent\Capabilities\Home\HomeTester;
use App\Services\Agent\Capabilities\Messenger\Drivers\Telegram\TelegramMessengerProvider;
use App\Services\Agent\Capabilities\Messenger\Drivers\Telegram\TgcliRunner;
use App\Services\Agent\Capabilities\Messenger\Inbound\MediaInterpreter;
use App\Services\Agent\Capabilities\Messenger\MessengerRegistry;
use App\Services\Agent\Capabilities\Messenger\MessengerService;
use App\Services\Agent\Capabilities\Messenger\MessengerTester;
use App\Services\Agent\Capabilities\Speech\Drivers\BrowserSttProvider;
use App\Services\Agent\Capabilities\Speech\Drivers\BrowserTtsProvider;
use App\Services\Agent\Capabilities\Speech\Drivers\OpenAiCompatibleSttProvider;
use App\Services\Agent\Capabilities\Speech\Drivers\OpenAiCompatibleTtsProvider;
use App\Services\Agent\Capabilities\Speech\SttRegistry;
use App\Services\Agent\Capabilities\Speech\SttService;
use App\Services\Agent\Capabilities\Speech\SttTester;
use App\Services\Agent\Capabilities\Speech\TtsRegistry;
use App\Services\Agent\Capabilities\Speech\TtsService;
use App\Services\Agent\Capabilities\Speech\TtsTester;
use App\Services\Agent\Capabilities\Vision\Drivers\ClaudeVisionProvider;
use App\Services\Agent\Capabilities\Vision\Drivers\NativeVisionProvider;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use App\Services\Agent\Capabilities\Vision\Drivers\NovitaVisionProvider;
use App\Services\Agent\Capabilities\Vision\NativeImageContextPreparer;
use App\Services\Agent\Capabilities\Vision\VisionImageStore;
use App\Services\Agent\Capabilities\Vision\VisionRegistry;
use App\Services\Agent\Capabilities\Draw\DrawRegistry;
use App\Services\Agent\Capabilities\Draw\DrawService;
use App\Services\Agent\Capabilities\Draw\DrawTester;
use App\Services\Agent\Capabilities\Draw\Drivers\NovitaDrawProvider;
use App\Services\Agent\Drawing\SvgRasterizer;
use App\Services\Agent\Capabilities\Vision\VisionService;
use App\Services\Agent\Capabilities\Vision\VisionTester;
use App\Services\Agent\Cleanup\PresetCleanupFactory;
use App\Services\Agent\Cleanup\PresetCleanupService;
use App\Services\Agent\Code\Adapters\Go\GoAdapter;
use App\Services\Agent\Code\Adapters\Node\GenericNodeAdapter;
use App\Services\Agent\Code\Adapters\Node\NextJsAdapter;
use App\Services\Agent\Code\Adapters\Node\ViteAdapter;
use App\Services\Agent\Code\Adapters\Php\GenericPhpAdapter;
use App\Services\Agent\Code\Adapters\Php\LaravelAdapter;
use App\Services\Agent\Code\Adapters\Php\SymfonyAdapter;
use App\Services\Agent\Code\Adapters\Python\PythonAdapter;
use App\Services\Agent\Code\CodeService;
use App\Services\Agent\Code\LspService;
use App\Services\Agent\Code\ProjectAdapterRegistry;
use App\Services\Agent\Code\WorkspaceTopologyService;
use App\Services\Agent\CommandExecutor;
use App\Services\Agent\CommandInstructionBuilder;
use App\Services\Agent\CommandLinter;
use App\Services\Agent\CommandParser;
use App\Services\Agent\CommandParserSmart;
use App\Services\Agent\CommandPreProcessor;
use App\Services\Agent\CommandPreRunner;
use App\Services\Agent\CommandResultPoolService;
use App\Services\Agent\Compaction\CompactionService;
use App\Services\Agent\Console\PluginConsoleService;
use App\Services\Agent\ContextBuilder\ContextBuilderFactory;
use App\Services\Agent\ContextModeResolver;
use App\Services\Agent\ContextWindow\MessageCountMeter;
use App\Services\Agent\Contract\ContractMemoWriter;
use App\Services\Agent\Contract\ContractRuntimeService;
use App\Services\Agent\Contract\ContractService;
use App\Services\Agent\Contract\JournalTraceReader;
use App\Services\Agent\Contract\MoodStateVectorAdapter;
use App\Services\Agent\Contract\NullStateVector;
use App\Services\Agent\Contract\TraceReaderRegistry;
use App\Services\Agent\Contract\VectorMemoryTraceReader;
use App\Services\Agent\EngineRegistry;
use App\Services\Agent\Enricher\CyclePromptEnricher;
use App\Services\Agent\Enricher\EnricherFactory;
use App\Services\Agent\Enricher\InnerVoiceEnricher;
use App\Services\Agent\Enricher\PersonContextEnricher;
use App\Services\Agent\Enricher\Rag\RagAggregatorService;
use App\Services\Agent\Enricher\Rag\RagAssemblyCache;
use App\Services\Agent\Enricher\Rag\RagContentFormatter;
use App\Services\Agent\Enricher\Rag\RagPipelineService;
use App\Services\Agent\Enricher\Rag\RagSectionRendererRegistry;
use App\Services\Agent\Enricher\Rag\RagSilentCache;
use App\Services\Agent\Enricher\Rag\Renderers\FilesSectionRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\JournalSectionRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\MemoryAdditionalRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\MemoryAssociativeRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\MemoryKeywordFallbackRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\MemoryKeywordRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\MemorySemanticAssociativeRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\MemorySemanticRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\OntologySectionRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\PersonsSectionRenderer;
use App\Services\Agent\Enricher\Rag\Renderers\SkillsSectionRenderer;
use App\Services\Agent\Enricher\Services\PresetInnerVoiceConfigService;
use App\Services\Agent\Enricher\Services\PresetRagConfigService;
use App\Services\Agent\EnvironmentInfoService;
use App\Services\Agent\Exchange\PresetExporter;
use App\Services\Agent\Exchange\PresetImporter;
use App\Services\Agent\Goals\GoalService;
use App\Services\Agent\Heart\HeartService;
use App\Services\Agent\Journal\JournalService;
use App\Services\Agent\Mcp\McpClient;
use App\Services\Agent\Mcp\McpServerRepository;
use App\Services\Agent\Providers\ClaudeModel;
use App\Services\Agent\Providers\LocalModel;
use App\Services\Agent\Providers\MockModel;
use App\Services\Agent\Memory\TextMemoryExporter;
use App\Services\Agent\Memory\TextMemoryImporter;
use App\Services\Agent\Memory\MemoryService;
use App\Services\Agent\Memory\PersonMemoryService;
use App\Services\Agent\Ontology\OntologyQueryService;
use App\Services\Agent\Ontology\OntologyService;
use App\Services\Agent\Orchestrator\AgentService;
use App\Services\Agent\Orchestrator\AgentTaskService;
use App\Services\Agent\Orchestrator\OrchestratorFactory;
use App\Services\Agent\Orchestrator\OrchestratorService;
use App\Services\Agent\PlaceholderService;
use App\Services\Agent\PluginExecutionContextBuilder;
use App\Services\Agent\PluginManager;
use App\Services\Agent\PluginManagerFactory;
use App\Services\Agent\PluginMetadataService;
use App\Services\Agent\PluginRegistry;
use App\Services\Agent\Plugins\AgentPlugin;
use App\Services\Agent\Plugins\AgentTaskPlugin;
use App\Services\Agent\Plugins\ArchivePlugin;
use App\Services\Agent\Plugins\BehaviorPlugin;
use App\Services\Agent\Plugins\BeingPlugin;
use App\Services\Agent\Plugins\CodePlugin;
use App\Services\Agent\Plugins\CompactPlugin;
use App\Services\Agent\Plugins\ContractPlugin;
use App\Services\Agent\Plugins\DocumentManagerPlugin;
use App\Services\Agent\Plugins\DopaminePlugin;
use App\Services\Agent\Plugins\GoalPlugin;
use App\Services\Agent\Plugins\HeartPlugin;
use App\Services\Agent\Plugins\HomePlugin;
use App\Services\Agent\Plugins\JournalPlugin;
use App\Services\Agent\Plugins\KnowledgePlugin;
use App\Services\Agent\Plugins\McpPlugin;
use App\Services\Agent\Plugins\MemoryPlugin;
use App\Services\Agent\Plugins\MessengerPlugin;
use App\Services\Agent\Plugins\MoodPlugin;
use App\Services\Agent\Plugins\MyselfPlugin;
use App\Services\Agent\Plugins\OntologyPlugin;
use App\Services\Agent\Plugins\PersonPlugin;
use App\Services\Agent\Plugins\PlaywrightBrowserPlugin;
use App\Services\Agent\Plugins\DrawPlugin;
use App\Contracts\Agent\Drawing\DrawingStoreInterface;
use App\Services\Agent\Drawing\DrawingStore;
use App\Services\Agent\Plugins\ProjectMapPlugin;
use App\Services\Agent\Plugins\PromptPlugin;
use App\Services\Agent\Plugins\RagQueryPlugin;
use App\Services\Agent\Plugins\ReflectPlugin;
use App\Services\Agent\Plugins\Related\PluginData\PresetPluginDataService;
use App\Services\Agent\Plugins\Related\VectorMemory\TfIdfService;
use App\Services\Agent\Plugins\RhythmPlugin;
use App\Services\Agent\Plugins\SandboxPlugin;
use App\Services\Agent\Plugins\SelfNotePlugin;
use App\Services\Agent\Plugins\ShellPlugin;
use App\Services\Agent\Plugins\SkillPlugin;
use App\Services\Agent\Plugins\SpawnPlugin;
use App\Services\Agent\Plugins\SpeakPlugin;
use App\Services\Agent\Plugins\SwitchPlugin;
use App\Services\Agent\Plugins\TerminalPlugin;
use App\Services\Agent\Plugins\VectorMemoryPlugin;
use App\Services\Agent\Plugins\WakePlugin;
use App\Services\Agent\Plugins\WorkspacePlugin;
use App\Services\Agent\PresetMetadataService;
use App\Services\Agent\PresetRegistry;
use App\Services\Agent\PresetSandboxService;
use App\Services\Agent\PresetService;
use App\Services\Agent\Prompt\ModePromptSwitcher;
use App\Services\Agent\Prompt\PresetPromptService;
use App\Services\Agent\Providers\DeepSeekModel;
use App\Services\Agent\Providers\FireworksModel;
use App\Services\Agent\Providers\NovitaModel;
use App\Services\Agent\Providers\OpenRouterModel;
use App\Services\Agent\Providers\QwenModel;
use App\Services\Agent\Providers\GrokModel;
use App\Services\Agent\PulseService;
use App\Services\Agent\Search\SearchDateParser;
use App\Services\Agent\ShortcodeManagerService;
use App\Services\Agent\ShortcodeScopeResolverService;
use App\Services\Agent\Skills\SkillLibraryService;
use App\Services\Agent\Skills\SkillService;
use App\Services\Agent\Spawn\SpawnService;
use App\Services\Agent\Status\AgentStatusService;
use App\Services\Agent\Terminal\TerminalService;
use App\Services\Agent\ToolCallParser;
use App\Services\Agent\ToolSchemaBuilder;
use App\Services\Agent\Usage\UsageRecorder;
use App\Services\Agent\VectorMemory\DefragService;
use App\Services\Agent\VectorMemory\EmbeddingAssociativeVectorMemoryService;
use App\Services\Agent\VectorMemory\EmbeddingVectorMemoryService;
use App\Services\Agent\VectorMemory\VectorMemoryAssociativeService;
use App\Services\Agent\VectorMemory\VectorMemoryExporter;
use App\Services\Agent\VectorMemory\VectorMemoryFactory;
use App\Services\Agent\VectorMemory\VectorMemoryImporter;
use App\Services\Agent\VectorMemory\VectorMemoryService;
use App\Services\Agent\Wake\PresetWaker;
use App\Services\Agent\Wake\WakeScheduleService;
use App\Services\Agent\Workspace\WorkspaceService;
use App\Services\Chat\PresetAccessService;
use Carbon\FactoryImmutable;
use Illuminate\Cache\CacheManager;
use Psr\Clock\ClockInterface;

class AiServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {

        $this->app->bind(PresetAccessServiceInterface::class, PresetAccessService::class);

        // Agent status: SINGLETON — keeps the phase stack of the cycle
        // running in this worker process (see AgentStatusService).
        $this->app->singleton(AgentStatusServiceInterface::class, AgentStatusService::class);
        $this->app->singleton(UsageRecorderInterface::class, UsageRecorder::class);

        $this->app->singleton(PulseServiceInterface::class, PulseService::class);

        $this->app->bind(McpClientInterface::class, McpClient::class);
        $this->app->bind(McpServerRepositoryInterface::class, McpServerRepository::class);

        $this->app->singleton(CommandResultPoolInterface::class, CommandResultPoolService::class);

        $this->app->singleton(SearchDateParserInterface::class, SearchDateParser::class);

        $options = $this->app->get(OptionsServiceInterface::class);

        $this->app->bind(PresetExporterInterface::class, PresetExporter::class);
        $this->app->bind(PresetImporterInterface::class, PresetImporter::class);

        $this->app->bind(MemoryExporterInterface::class, TextMemoryExporter::class);
        $this->app->bind(MemoryImporterInterface::class, TextMemoryImporter::class);
        $this->app->bind(VectorMemoryImporterInterface::class, VectorMemoryImporter::class);
        $this->app->bind(VectorMemoryExporterInterface::class, VectorMemoryExporter::class);

        $this->app->singleton(MemoryServiceInterface::class, MemoryService::class);
        $this->app->singleton(PersonMemoryServiceInterface::class, PersonMemoryService::class);

        $this->app->singleton(RagSilentCacheInterface::class, function ($app) {
            return new RagSilentCache(
                $app->make(\Illuminate\Contracts\Cache\Repository::class),
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->bind(RagPipelineServiceInterface::class, RagPipelineService::class);

        $this->app->singleton(RagAssemblyCacheInterface::class, function ($app) {
            return new RagAssemblyCache(
                $app->make(\Illuminate\Contracts\Cache\Repository::class),
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->bind(InnerVoiceEnricherInterface::class, InnerVoiceEnricher::class);
        $this->app->bind(CyclePromptEnricherInterface::class, CyclePromptEnricher::class);
        $this->app->bind(PresetInnerVoiceConfigServiceInterface::class, PresetInnerVoiceConfigService::class);

        $this->app->singleton(RagSectionRendererRegistryInterface::class, function ($app) {
            $pulse = $app->make(\App\Contracts\Agent\PulseServiceInterface::class);
            return new RagSectionRendererRegistry([
                // Memory renderers — temporally anchored via $memory->getCreatedAt()
                new MemorySemanticAssociativeRenderer($pulse),
                new MemorySemanticRenderer($pulse),
                new MemoryAssociativeRenderer($pulse),
                new MemoryKeywordRenderer($pulse),
                new MemoryKeywordFallbackRenderer($pulse),
                new MemoryAdditionalRenderer($pulse),
                // Journal — temporally anchored via $entry->recorded_at
                new JournalSectionRenderer($pulse),
                // Non-temporal renderers — pulse label is meaningless here, so
                // these keep their original constructors with no extra deps.
                new SkillsSectionRenderer(),
                new OntologySectionRenderer(),
                new FilesSectionRenderer(),
                new PersonsSectionRenderer(),
            ]);
        });

        $this->app->singleton(
            RagContentFormatterInterface::class,
            RagContentFormatter::class,
        );

        $this->app->singleton(
            RagAggregatorServiceInterface::class,
            RagAggregatorService::class,
        );


        $this->app->bind(PresetRagConfigServiceInterface::class, PresetRagConfigService::class);
        $this->app->bind(PersonContextEnricherInterface::class, PersonContextEnricher::class);
        $this->app->singleton(EnricherFactoryInterface::class, EnricherFactory::class);

        $this->app->bind(TfIdfServiceInterface::class, TfIdfService::class);

        $this->app->singleton(JournalServiceInterface::class, JournalService::class);

        $this->app->singleton(CompactionServiceInterface::class, CompactionService::class);

        $this->app->singleton(OntologyServiceInterface::class, OntologyService::class);
        $this->app->bind(OntologyQueryServiceInterface::class, OntologyQueryService::class);

        $this->registerCapabilities();

        // Files of images shown to a native-vision model (see VisionImageStore).
        $this->app->singleton(VisionImageStore::class, fn ($app) => new VisionImageStore(
            $app->make(\Illuminate\Contracts\Filesystem\Factory::class)->disk('local'),
            $app->make(LoggerInterface::class),
        ));

        // Optional dependency of Agent: must be bound explicitly, otherwise the
        // container (Laravel 11+) silently injects the parameter's default null.
        $this->app->singleton(NativeImageContextPreparer::class);

        $this->app->singleton(TgcliRunner::class, fn ($app) => new TgcliRunner(
            $app->make(\Illuminate\Process\Factory::class),
            $app->make(\Psr\Log\LoggerInterface::class),
            config('messenger.telegram.binary'),
            config('messenger.telegram.timeout'),
        ));


        // VectorMemoryFactory
        $this->app->singleton(VectorMemoryFactoryInterface::class, function ($app) {
            return new VectorMemoryFactory(
                flatTfidf:             $app->make(VectorMemoryService::class),
                associativeTfidf:      $app->make(VectorMemoryAssociativeService::class),
                flatEmbedding:         $app->make(EmbeddingVectorMemoryService::class),
                associativeEmbedding:  $app->make(EmbeddingAssociativeVectorMemoryService::class),
            );
        });

        $this->app->bind(DefragServiceInterface::class, DefragService::class);

        $this->app->bind(WorkspaceServiceInterface::class, WorkspaceService::class);

        $this->app->singleton(AgentServiceInterface::class, AgentService::class);
        $this->app->singleton(OrchestratorInterface::class, OrchestratorService::class);
        $this->app->bind(OrchestratorFactoryInterface::class, OrchestratorFactory::class);
        $this->app->singleton(AgentTaskServiceInterface::class, AgentTaskService::class);
        $this->app->singleton(GoalServiceInterface::class, GoalService::class);

        $this->app->singleton(\App\Services\Agent\Skills\SkillLoadService::class);
        $this->app->singleton(\App\Services\Agent\Skills\SkillToolGate::class);

        $this->app->singleton(SkillServiceInterface::class, SkillService::class);

        $this->app->singleton(SkillLibraryServiceInterface::class, SkillLibraryService::class);

        $this->app->bind(HeartServiceInterface::class, HeartService::class);

        $this->app->bind(PresetSandboxServiceInterface::class, PresetSandboxService::class);

        $this->app->bind(ContextMeterInterface::class, MessageCountMeter::class);

        $this->app->bind(\App\Services\Agent\ContextBuilder\ContextInjectionService::class);
        // Must be bound: an optional constructor argument of an unbound class is left null
        $this->app->bind(\App\Services\Agent\ContextBuilder\DeskPlacer::class);
        $this->app->bind(ContextBuilderFactoryInterface::class, ContextBuilderFactory::class);
        $this->app->singleton(ShortcodeScopeResolverServiceInterface::class, ShortcodeScopeResolverService::class);
        $this->app->singleton(PlaceholderServiceInterface::class, PlaceholderService::class);
        $this->app->singleton(ShortcodeManagerServiceInterface::class, ShortcodeManagerService::class);
        $this->app->bind(EnvironmentInfoServiceInterface::class, EnvironmentInfoService::class);

        $this->app->singleton(AgentJobServiceInterface::class, AgentJobService::class);
        $this->app->singleton(AgentJobServiceFactoryInterface::class, AgentJobServiceFactory::class);
        $this->app->singleton(CommandInstructionBuilderInterface::class, CommandInstructionBuilder::class);
        $this->app->bind(CommandPreProcessorInterface::class, CommandPreProcessor::class);

        $this->app->bind(CommandParserInterface::class, function ($app) use ($options) {
            $parserMode = $options->get('agent_command_parser_mode', 'smart');
            switch ($parserMode) {
                case 'smart':
                    return $app->make(CommandParserSmart::class);
                    break;
            }
            return $app->make(CommandParser::class);
        });

        $this->app->bind(ToolCallParserInterface::class, ToolCallParser::class);
        $this->app->bind(ToolSchemaBuilderInterface::class, ToolSchemaBuilder::class);

        $this->app->bind(CommandExecutorInterface::class, CommandExecutor::class);
        $this->app->bind(CommandLinterInterface::class, CommandLinter::class);

        $this->app->bind(CommandPreRunnerInterface::class, CommandPreRunner::class);

        $this->app->singleton(PluginRegistryInterface::class, function ($app) {

            $registry = $app->make(PluginRegistry::class);
            $this->registerPlugins($registry, $app);

            return $registry;
        });

        $this->app->bind(PresetMetadataServiceInterface::class, PresetMetadataService::class);
        $this->app->bind(PluginMetadataServiceInterface::class, PluginMetadataService::class);
        $this->app->bind(ContextModeResolverInterface::class, ContextModeResolver::class);

        $this->app->singleton(PluginExecutionContextBuilderInterface::class, PluginExecutionContextBuilder::class);
        $this->app->singleton(PluginManagerInterface::class, PluginManager::class);
        $this->app->singleton(PluginManagerFactoryInterface::class, PluginManagerFactory::class);

        $this->app->singleton(EngineRegistryInterface::class, function ($app) {
            $httpFactory = $app->make(HttpFactory::class);
            $logger = $app->make(LoggerInterface::class);
            $cache = $app->make(CacheManager::class);
            $enginesConfig = $app['config']->get('ai.engines', []);
            $registry = new EngineRegistry($httpFactory, $logger, $cache, $enginesConfig);
            $this->registerEngines($registry, $httpFactory, $logger, $cache);

            return $registry;
        });
        $this->app->bind(AgentMessageServiceInterface::class, AgentMessageService::class);
        $this->app->singleton(PresetPromptServiceInterface::class, PresetPromptService::class);
        $this->app->singleton(ModePromptSwitcherInterface::class, ModePromptSwitcher::class);
        $this->app->singleton(PresetPluginDataServiceInterface::class, PresetPluginDataService::class);
        $this->app->bind(PresetServiceInterface::class, PresetService::class);
        $this->app->singleton(PresetRegistryInterface::class, PresetRegistry::class);

        $this->app->singleton(AgentActionsHandlerInterface::class, AgentActionsHandler::class);
        $this->app->singleton(AgentActionsInterface::class, AgentActions::class);
        $this->app->singleton(AgentInterface::class, Agent::class);

        $this->app->bind(PresetCleanupFactoryInterface::class, PresetCleanupFactory::class);
        $this->app->singleton(PresetCleanupServiceInterface::class, PresetCleanupService::class);

        $this->app->bind(SpawnServiceInterface::class, SpawnService::class);

        $this->app->bind(MediaInterpreter::class, fn ($app) => new MediaInterpreter(
            $app->make(SttServiceInterface::class),
            $app->make(VisionServiceInterface::class),
            $app->make(LoggerInterface::class),
            storage_path('app/messenger_tmp'),
            $app->make(NativeImageIntake::class),
        ));

        $this->app->singleton(TerminalServiceInterface::class, TerminalService::class);

        // Registering adapters as tagged services
        $this->app->tag([
            GenericPhpAdapter::class,
            LaravelAdapter::class,
            SymfonyAdapter::class,
            NextJsAdapter::class,
            GenericNodeAdapter::class,
            ViteAdapter::class,
            PythonAdapter::class,
            GoAdapter::class
        ], 'project.adapters');

        // Registry
        $this->app->singleton(ProjectAdapterRegistryInterface::class, function ($app) {
            return new ProjectAdapterRegistry(
                $app->tagged('project.adapters')
            );
        });

        // WorkspaceTopologyService
        $this->app->singleton(WorkspaceTopologyServiceInterface::class, function ($app) {
            return new WorkspaceTopologyService(
                $app->make(SandboxManagerInterface::class),
                $app->make(PresetSandboxServiceInterface::class),
                $app->make(PluginMetadataServiceInterface::class),
                $app->make(ProjectAdapterRegistryInterface::class),
                $app->make(LoggerInterface::class),
            );
        });

        $this->app->bind(CodeServiceInterface::class, CodeService::class);

        $this->app->singleton(LspServiceInterface::class, LspService::class);

        $this->app->bind(BrowserServiceInterface::class, BrowserService::class);

        // --- core services -------------------------------------------------------
        $this->app->bind(ContractServiceInterface::class, ContractService::class);
        $this->app->bind(ContractRuntimeServiceInterface::class, ContractRuntimeService::class);

        // --- state vector: mood adapter if the mood plugin exists in the system,
        //     else a null vector -------------------------------------------------
        // MoodPlugin is registered unconditionally (see getBuiltInPlugins), so in a
        // standard build this always resolves to the adapter. NullStateVector is the
        // fallback for a build where the mood plugin is removed entirely. Per-preset
        // "mood disabled" is NOT handled here — that case surfaces as an empty vector
        // inside the adapter (no stored states → ACC/DEC contracts unsatisfiable),
        // which is the same observable result one level down.
        $this->app->bind(StateVectorInterface::class, function ($app) {
            $registry = $app->make(\App\Contracts\Agent\PluginRegistryInterface::class); // VERIFY name
            $mood = $registry->get('mood');
            return $mood !== null
                ? $app->make(MoodStateVectorAdapter::class)
                : $app->make(NullStateVector::class);
        });

        // --- trace readers (tagged) ----------------------------------------------
        // Add one more reader to the tag to support a new source later; nothing else
        // changes.
        $this->app->tag([
            JournalTraceReader::class,
            VectorMemoryTraceReader::class,
        ], 'contract.trace_readers');

        $this->app->bind(TraceReaderRegistry::class, function ($app) {
            return new TraceReaderRegistry($app->tagged('contract.trace_readers'));
        });

        // --- memo writer: append-to-memo sink for inject_memo --------------------
        // Wired to the SelfNote (memo) plugin's metadata slot. Appends rather than
        // overwrites, so contract-injected lines coexist with the agent's own note.
        $this->app->bind(ContractMemoWriterInterface::class, ContractMemoWriter::class);

        $this->app->singleton(WakeScheduleServiceInterface::class, WakeScheduleService::class);

        $this->app->bind(PluginConsoleServiceInterface::class, PluginConsoleService::class);

    }

    /**
     * Capabilities in display order, each with its driver classes.
     *
     * The registry is tagged 'capabilities', the drivers '<capability>.drivers',
     * the tester 'capability.testers'. Nothing outside this table lists them,
     * so a new capability is one entry here and a new driver one class in a
     * list. A composer package can do the same from its own provider by tagging
     * its classes.
     *
     * @var array<string, array{registry: class-string, drivers: list<class-string>, tester: class-string|null}>
     */
    protected const CAPABILITIES = [
        'embedding' => [
            'registry' => EmbeddingRegistry::class,
            'drivers'  => [NovitaEmbeddingProvider::class],
            'tester'   => EmbeddingTester::class,
        ],
        'vision' => [
            'registry' => VisionRegistry::class,
            // Native: the preset's own chat model sees images. Built unbound;
            // makeForPreset() binds the preset (PresetBoundProviderInterface).
            'drivers'  => [NovitaVisionProvider::class, ClaudeVisionProvider::class, NativeVisionProvider::class],
            'tester'   => VisionTester::class,
        ],
        'draw' => [
            'registry' => DrawRegistry::class,
            // Image generation models. Drawing with code (SVG) is not a driver:
            // the draw tool renders it itself through SvgRasterizerInterface.
            'drivers'  => [NovitaDrawProvider::class],
            'tester'   => DrawTester::class,
        ],
        'messenger' => [
            'registry' => MessengerRegistry::class,
            'drivers'  => [TelegramMessengerProvider::class],
            'tester'   => MessengerTester::class,
        ],
        'stt' => [
            'registry' => SttRegistry::class,
            'drivers'  => [BrowserSttProvider::class, OpenAiCompatibleSttProvider::class],
            'tester'   => SttTester::class,
        ],
        'tts' => [
            'registry' => TtsRegistry::class,
            'drivers'  => [BrowserTtsProvider::class, OpenAiCompatibleTtsProvider::class],
            'tester'   => TtsTester::class,
        ],
        'home' => [
            'registry' => HomeRegistry::class,
            'drivers'  => [HomeAssistantProvider::class],
            'tester'   => HomeTester::class,
        ],
    ];

    /**
     * Wire capability registries, drivers, testers and their services.
     *
     * Registries are singletons so driver prototypes are built once. Drivers
     * are built per use by CapabilityDriverFactoryInterface: the container
     * autowires them and passes the stored config by name.
     */
    protected function registerCapabilities(): void
    {
        $this->app->bind(CapabilityDriverFactoryInterface::class, ContainerDriverFactory::class);

        $registries = [];
        $testers    = [];

        foreach (self::CAPABILITIES as $capability => $spec) {
            $tag = "{$capability}.drivers";
            $this->app->tag($spec['drivers'], $tag);
            $this->app->when($spec['registry'])->needs('$drivers')->giveTagged($tag);
            $this->app->singleton($spec['registry']);

            $registries[] = $spec['registry'];
            if ($spec['tester'] !== null) {
                $testers[] = $spec['tester'];
            }
        }

        $this->app->tag($registries, 'capabilities');
        $this->app->tag($testers, 'capability.testers');

        $this->app->when(CapabilityCatalog::class)->needs('$registries')->giveTagged('capabilities');
        $this->app->when(CapabilityCatalog::class)->needs('$testers')->giveTagged('capability.testers');
        $this->app->singleton(CapabilityCatalogInterface::class, CapabilityCatalog::class);

        // Wall clock for capabilities (Carbon's default factory: honours setTestNow).
        $this->app->singleton(ClockInterface::class, fn () => FactoryImmutable::getDefaultInstance());

        $this->registerHome();

        // Driver primitives that are not part of the stored config.
        $this->app->when(TelegramMessengerProvider::class)
            ->needs('$baseDataDir')
            ->giveConfig('messenger.telegram.data_dir');

        $this->app->singleton(EmbeddingServiceInterface::class, EmbeddingService::class);
        $this->app->singleton(VisionServiceInterface::class, VisionService::class);
        $this->app->singleton(DrawServiceInterface::class, DrawService::class);
        // SVG → PNG for anything that needs to see SVG (the draw tool first).
        $this->app->singleton(SvgRasterizerInterface::class, SvgRasterizer::class);
        // An agent's gallery of pictures (draw tool), on the local disk.
        $this->app->when(DrawingStore::class)
            ->needs(\Illuminate\Contracts\Filesystem\Filesystem::class)
            ->give(fn ($app) => $app->make(\Illuminate\Contracts\Filesystem\Factory::class)->disk('local'));
        $this->app->singleton(DrawingStoreInterface::class, DrawingStore::class);
        // How an agent chose to appear (Agent tool, self-image), on the local disk.
        $this->app->when(\App\Services\Agent\Drawing\SelfImageService::class)
            ->needs(\Illuminate\Contracts\Filesystem\Filesystem::class)
            ->give(fn ($app) => $app->make(\Illuminate\Contracts\Filesystem\Factory::class)->disk('local'));
        $this->app->singleton(
            \App\Contracts\Agent\Drawing\SelfImageServiceInterface::class,
            \App\Services\Agent\Drawing\SelfImageService::class
        );
        $this->app->singleton(MessengerServiceInterface::class, MessengerService::class);
        $this->app->singleton(SttServiceInterface::class, SttService::class);
        $this->app->singleton(TtsServiceInterface::class, TtsService::class);
    }

    /**
     * Home capability internals. The detectors' tag order is their precedence:
     * the first one that finds a problem with an entity wins (a missing entity
     * is not also reported as stale).
     */
    protected function registerHome(): void
    {
        // Decoding camera frames to tell "moved" from "still".
        $this->app->singleton(FrameSignatureInterface::class, GdFrameSignature::class);
        $this->app->singleton(SleeperInterface::class, LaravelSleeper::class);
        // Integration-specific PTZ naming; another camera brand = another resolver.
        $this->app->singleton(PtzResolverInterface::class, ReolinkPtzResolver::class);

        $this->app->tag([
            MissingEntityDetector::class,
            UnavailableDetector::class,
            BatteryDetector::class,
            DoubtDetector::class,
            OpenTooLongDetector::class,
        ], 'home.alert_detectors');

        $this->app->when(HomeService::class)->needs('$detectors')->giveTagged('home.alert_detectors');
        $this->app->singleton(HomeServiceInterface::class, HomeService::class);

        // Events: what each change is. First answer wins (see EventClassifierInterface).
        $this->app->tag([
            UnavailableClassifier::class,
            WakeOnClassifier::class,
            MotionClassifier::class,
            DefaultClassifier::class,
        ], 'home.event_classifiers');
        $this->app->when(HomeEventRouter::class)->needs('$classifiers')->giveTagged('home.event_classifiers');
        $this->app->bind(PresetWakerInterface::class, PresetWaker::class);

        $this->app->when(HomeFormatter::class)->needs('$timezone')->giveConfig('app.timezone', 'UTC');
        $this->app->singleton(HomeFormatter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(LoggerInterface $log, ConnectionInterface $db): void
    {
    }

    /**
     * Register all plugins with the registry
     */
    protected function registerPlugins(PluginRegistryInterface $registry, $app): void
    {
        $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;

        foreach ($this->getAllAvailablePlugins() as $pluginClass) {
            try {
                $plugin   = $app->make($pluginClass);
                $existing = $registry->allRegistered()[$plugin->getName()] ?? null;

                if ($existing !== null && get_class($existing) !== $pluginClass) {
                    $logger?->warning("Plugin '{$plugin->getName()}' ({$pluginClass}) overrides " . get_class($existing));
                }

                $registry->register($plugin);
            } catch (\Throwable $e) {
                $logger?->error("Failed to register plugin {$pluginClass}: " . $e->getMessage());
            }
        }

        $mood  = $registry->get('mood');
        $heart = $registry->get('heart');
        if ($mood instanceof MoodInfluencerInterface && $heart instanceof HeartPlugin) {
            $heart->setMoodInfluencer($mood);
        }
    }

    /**
     * Get all available plugins from built-in and composer packages
     *
     * @return array
     */
    protected function getAllAvailablePlugins(): array
    {
        $plugins = array_merge(
            $this->getBuiltInPlugins(),
            $this->discoverComposerPlugins(),
            $this->discoverLocalPlugins(),
        );
        return $this->filterAvailablePlugins(array_values(array_unique($plugins)));
    }

    /**
     * User-local plugins from app/Services/Agent/Plugins/Local (git-ignored).
     * Only *Plugin.php files are treated as plugins; anything else
     * (subfolders, helpers) is just autoloadable support code.
     */
    protected function discoverLocalPlugins(): array
    {
        $dir = app_path('Services/Agent/Plugins/Local');
        if (!is_dir($dir)) {
            return [];
        }

        $found = [];
        foreach (glob($dir . '/*Plugin.php') ?: [] as $file) {
            $class = 'App\\Services\\Agent\\Plugins\\Local\\' . basename($file, '.php');

            try {
                if (!class_exists($class)) {
                    continue;
                }
                $ref = new \ReflectionClass($class);
                if ($ref->isInstantiable() && $ref->implementsInterface(CommandPluginInterface::class)) {
                    $found[] = $class;
                }
            } catch (\Throwable $e) {
                // syntax error in a local plugin must not take the whole app down
                logger()->error("Local plugin {$class} skipped: " . $e->getMessage());
            }
        }

        return $found;
    }

    /**
     * Get built-in plugins
     *
     * @return array
     */
    protected function getBuiltInPlugins(): array
    {
        return [
            AgentPlugin::class,
            SpeakPlugin::class,
            JournalPlugin::class,
            VectorMemoryPlugin::class,
            MemoryPlugin::class,
            RagQueryPlugin::class,
            OntologyPlugin::class,
            PersonPlugin::class,
            KnowledgePlugin::class,
            ContractPlugin::class,
            WakePlugin::class,
            BehaviorPlugin::class,
            SandboxPlugin::class,
            CodePlugin::class,
            ProjectMapPlugin::class,
            DocumentManagerPlugin::class,
            TerminalPlugin::class,
            ShellPlugin::class,
            McpPlugin::class,
            PromptPlugin::class,
            SwitchPlugin::class,
            SpawnPlugin::class,
            DopaminePlugin::class,
            MoodPlugin::class,
            MyselfPlugin::class,
            SelfNotePlugin::class,
            ReflectPlugin::class,
            CompactPlugin::class,
            ArchivePlugin::class,
            PlaywrightBrowserPlugin::class,
            DrawPlugin::class,
            WorkspacePlugin::class,
            GoalPlugin::class,
            AgentTaskPlugin::class,
            SkillPlugin::class,
            HeartPlugin::class,
            BeingPlugin::class,
            RhythmPlugin::class,
            MessengerPlugin::class,
            HomePlugin::class,
        ];
    }

    /**
     * Discover plugins from composer packages
     *
     * @return array
     */
    protected function discoverComposerPlugins(): array
    {
        $discovered = [];

        // Method 1: From config - manual registration
        $configPlugins = config('ai.plugins.composer', []);
        $discovered = $configPlugins;

        // Method 2: Tagged services - automatic registration
        try {
            $taggedPlugins = $this->app->tagged('agent.plugins');
            foreach ($taggedPlugins as $plugin) {
                if (is_object($plugin)) {
                    $discovered[] = get_class($plugin);
                } elseif (is_string($plugin)) {
                    $discovered[] = $plugin;
                }
            }
        } catch (\Exception $e) {
            // This is normal, no tagged services found
        }

        return array_unique($discovered);
    }

    /**
     * Filter plugins by availability configuration
     *
     * @param array $plugins
     * @return array
     */
    protected function filterAvailablePlugins(array $plugins): array
    {
        $available = [];

        foreach ($plugins as $pluginClass) {
            $pluginName = $this->getPluginNameFromClass($pluginClass);

            if (config("ai.plugins.{$pluginName}.available", true)) {
                $available[] = $pluginClass;
            }
        }

        return $available;
    }

    /**
     * Extract plugin name from class name
     *
     * @param string $pluginClass
     * @return string
     */
    protected function getPluginNameFromClass(string $pluginClass): string
    {
        $className = class_basename($pluginClass);
        return strtolower(str_replace('Plugin', '', $className));
    }

    /**
     * Register engines with discovery support
     */
    protected function registerEngines(
        EngineRegistryInterface $registry,
        HttpFactory $httpFactory,
        LoggerInterface $logger,
        CacheManager $cache
    ): void {
        $enginesConfig = config('ai.engines', []);
        $registeredDefault = false;

        foreach ($enginesConfig as $engineName => $engineConfig) {
            if (!($engineConfig['enabled'] ?? false)) {
                continue;
            }

            $engine = $this->createEngine($engineName, $httpFactory, $logger, $cache, $engineConfig);
            if ($engine) {
                $isDefault = $engineConfig['is_default'] ?? false;
                $registry->register($engine, $isDefault);

                if ($isDefault) {
                    $registeredDefault = true;
                }
            }
        }

        if (!$registeredDefault) {
            $fallbackEngine = config('ai.global.fallback_engine', 'mock');
            if ($registry->has($fallbackEngine)) {
                $registry->setDefaultEngine($fallbackEngine);
            }
        }
    }

    /**
     * Create an engine instance with composer support
     */
    protected function createEngine(
        string $engineName,
        HttpFactory $httpFactory,
        LoggerInterface $logger,
        CacheManager $cache,
        array $config
    ): ?object {

        if (isset($config['class'])) {
            try {
                $engineClass = $config['class'];
                if (class_exists($engineClass)) {
                    return new $engineClass($httpFactory, $logger, $cache, $config);
                }
            } catch (\Throwable $e) {
                $logger->warning("Failed to create custom engine {$engineName}: " . $e->getMessage());
            }
        }

        switch ($engineName) {
            case 'mock':
                return new MockModel($httpFactory, $logger, $cache, $config);
            case 'claude':
                return new ClaudeModel($httpFactory, $logger, $cache, $config);
            case 'local':
                return new LocalModel($httpFactory, $logger, $cache, $config);
            case 'novita':
                return new NovitaModel($httpFactory, $logger, $cache, $config);
            case 'fireworks':
                return new FireworksModel($httpFactory, $logger, $cache, $config);
            case 'deepseek':
                return new DeepSeekModel($httpFactory, $logger, $cache, $config);
            case 'openrouter':
                return new OpenRouterModel($httpFactory, $logger, $cache, $config);
            case 'qwen':
                return new QwenModel($httpFactory, $logger, $cache, $config);
            case 'grok':
                return new GrokModel($httpFactory, $logger, $cache, $config);
            default:
                $logger->warning("Unknown AI engine: {$engineName}");
                return null;
        }
    }

}
