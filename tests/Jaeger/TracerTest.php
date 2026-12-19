<?php

namespace Jaeger\Tests;

use Jaeger\Reporter\ReporterInterface;
use Jaeger\Sampler\SamplerInterface;
use Jaeger\Scope;
use Jaeger\ScopeManager;
use Jaeger\Span;
use Jaeger\SpanContext;
use Jaeger\Tracer;
use OpenTracing\Exceptions\UnsupportedFormat;
use OpenTracing\NoopSpanContext;
use OpenTracing\Reference;
use OpenTracing\Span as OTSpan;
use OpenTracing\StartSpanOptions;
use OpenTracing\UnsupportedFormatException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use const Jaeger\BAGGAGE_HEADER_PREFIX;
use const Jaeger\DEBUG_ID_HEADER_KEY;
use const Jaeger\TRACE_ID_HEADER;
use const Jaeger\ZIPKIN_SPAN_FORMAT;
use const OpenTracing\Formats\TEXT_MAP;

class TracerTest extends TestCase
{
    /**
     * @var ReporterInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $reporter;

    /**
     * @var SamplerInterface|\PHPUnit\Framework\MockObject\MockObject
     */
    private $sampler;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var ScopeManager|\PHPUnit\Framework\MockObject\MockObject
     */
    private $scopeManager;

    /**
     * @var Tracer
     */
    private $tracer;

    /**
     * @var string
     */
    private $serviceName = 'test-service';

    /**
     * @var string
     */
    private $operationName = 'test-operation';

    public function setUp(): void
    {
        $this->scopeManager = $this->createMock(ScopeManager::class);
        $this->sampler = $this->createMock(SamplerInterface::class);
        $this->reporter = $this->createMock(ReporterInterface::class);
        $this->logger = new NullLogger();

        $this->tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler, true, $this->logger, $this->scopeManager);
    }

    public function testStartSpan(): void
    {
        $span = $this->tracer->startSpan($this->operationName);

        $this->assertEquals($this->operationName, $span->getOperationName());
    }

   public function testStartActiveSpan(): void
   {
        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $tracer->startActiveSpan('test-operation1');
        $this->assertEquals('test-operation1', $tracer->getActiveSpan()->getOperationName());

        $scope = $tracer->startActiveSpan('test-operation2');
        $this->assertEquals('test-operation2', $tracer->getActiveSpan()->getOperationName());
        $scope->close();

        $this->assertEquals('test-operation1', $tracer->getActiveSpan()->getOperationName());
   }

    /** @test */
    public function shouldUseActiveSpanAsImplicitParentOfStartedSpan(): void
    {
        // The sampler is only consulted for the root span, not for its child.
        $this->sampler->expects($this->once())
            ->method('isSampled')
            ->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $parentSpan = $tracer->startActiveSpan('parent-operation')->getSpan();
        $parentSpan->addBaggageItem('baggage-key', 'baggage-value');

        $span = $tracer->startSpan($this->operationName);

        $parentContext = $parentSpan->getContext();
        $context = $span->getContext();

        $this->assertSame($parentContext->getTraceId(), $context->getTraceId());
        $this->assertSame($parentContext->getSpanId(), $context->getParentId());
        $this->assertNotSame($parentContext->getSpanId(), $context->getSpanId());
        $this->assertSame($parentContext->getFlags(), $context->getFlags());
        $this->assertSame('baggage-value', $span->getBaggageItem('baggage-key'));
    }

    /** @test */
    public function shouldUseActiveSpanAsImplicitParentWhenOptionsAreStartSpanOptions(): void
    {
        $this->sampler->method('isSampled')->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $parentContext = $tracer->startActiveSpan('parent-operation')->getSpan()->getContext();

        $span = $tracer->startSpan($this->operationName, StartSpanOptions::create(['tags' => ['foo' => 'bar']]));

        $this->assertSame($parentContext->getTraceId(), $span->getContext()->getTraceId());
        $this->assertSame($parentContext->getSpanId(), $span->getContext()->getParentId());
    }

    /** @test */
    public function shouldUseActiveSpanAsImplicitParentWhenNoChildOfReferenceIsGiven(): void
    {
        $this->sampler->method('isSampled')->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $parentContext = $tracer->startActiveSpan('parent-operation')->getSpan()->getContext();

        $reference = new Reference(Reference::FOLLOWS_FROM, new SpanContext('other-trace-id', 'other-span-id', null, 1));
        $span = $tracer->startSpan($this->operationName, ['references' => [$reference]]);

        $this->assertSame($parentContext->getTraceId(), $span->getContext()->getTraceId());
        $this->assertSame($parentContext->getSpanId(), $span->getContext()->getParentId());
    }

    /** @test */
    public function shouldLookUpActiveSpanOnceWhenStartingSpan(): void
    {
        $parentContext = new SpanContext('trace-id', 'span-id', null, 1);

        $span = $this->createMock(Span::class);
        $span->expects($this->once())->method('getContext')->willReturn($parentContext);

        $scope = $this->createMock(Scope::class);
        $scope->method('getSpan')->willReturn($span);

        $this->scopeManager->expects($this->once())->method('getActive')->willReturn($scope);
        $this->sampler->expects($this->never())->method('isSampled');

        $context = $this->tracer->startSpan($this->operationName)->getContext();

        $this->assertSame('trace-id', $context->getTraceId());
        $this->assertSame('span-id', $context->getParentId());
        $this->assertNotSame('span-id', $context->getSpanId());
        $this->assertSame(1, $context->getFlags());
    }

    /** @test */
    public function shouldStartRootSpanWhenNoSpanIsActive(): void
    {
        $this->sampler->expects($this->once())
            ->method('isSampled')
            ->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $context = $tracer->startSpan($this->operationName)->getContext();

        $this->assertNull($context->getParentId());
        $this->assertSame($context->getTraceId(), $context->getSpanId());
    }

    /** @test */
    public function shouldStartRootSpanWhenActiveScopeIsClosed(): void
    {
        $this->sampler->expects($this->exactly(2))
            ->method('isSampled')
            ->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $scope = $tracer->startActiveSpan('parent-operation');
        $parentContext = $scope->getSpan()->getContext();
        $scope->close();

        $context = $tracer->startSpan($this->operationName)->getContext();

        $this->assertNull($context->getParentId());
        $this->assertNotSame($parentContext->getTraceId(), $context->getTraceId());
    }

    /** @test */
    public function shouldIgnoreActiveSpanWhenRequested(): void
    {
        $this->sampler->expects($this->exactly(2))
            ->method('isSampled')
            ->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $parentContext = $tracer->startActiveSpan('parent-operation')->getSpan()->getContext();

        $context = $tracer->startSpan($this->operationName, ['ignore_active_span' => true])->getContext();

        $this->assertNull($context->getParentId());
        $this->assertNotSame($parentContext->getTraceId(), $context->getTraceId());
    }

    /** @test */
    public function shouldIgnoreActiveSpanWhenStartingActiveSpan(): void
    {
        $this->sampler->expects($this->exactly(2))
            ->method('isSampled')
            ->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $parentContext = $tracer->startActiveSpan('parent-operation')->getSpan()->getContext();

        $scope = $tracer->startActiveSpan($this->operationName, ['ignore_active_span' => true]);
        $context = $scope->getSpan()->getContext();

        $this->assertNull($context->getParentId());
        $this->assertNotSame($parentContext->getTraceId(), $context->getTraceId());
    }

    /** @test */
    public function shouldPreferExplicitParentOverActiveSpan(): void
    {
        // The sampler is only consulted for the two root spans, not for their children.
        $this->sampler->expects($this->exactly(2))
            ->method('isSampled')
            ->willReturn([true, []]);

        $tracer = new Tracer($this->serviceName, $this->reporter, $this->sampler);

        $activeContext = $tracer->startActiveSpan('active-operation')->getSpan()->getContext();
        $explicitParent = $tracer->startSpan('explicit-parent', ['ignore_active_span' => true]);
        $explicitContext = $explicitParent->getContext();

        $childOfSpan = $tracer->startSpan('child-of-span', ['child_of' => $explicitParent]);
        $childOfContext = $tracer->startSpan('child-of-context', ['child_of' => $explicitContext]);

        foreach ([$childOfSpan, $childOfContext] as $span) {
            $this->assertSame($explicitContext->getTraceId(), $span->getContext()->getTraceId());
            $this->assertSame($explicitContext->getSpanId(), $span->getContext()->getParentId());
            $this->assertNotSame($activeContext->getTraceId(), $span->getContext()->getTraceId());
        }
    }

    /** @test */
    public function shouldStartRootSpanWhenActiveSpanHasForeignContext(): void
    {
        $this->sampler->expects($this->once())
            ->method('isSampled')
            ->willReturn([false, []]);

        $span = $this->createMock(OTSpan::class);
        $span->method('getContext')->willReturn(new NoopSpanContext());

        $scope = $this->createMock(Scope::class);
        $scope->method('getSpan')->willReturn($span);

        $this->scopeManager->method('getActive')->willReturn($scope);

        $context = $this->tracer->startSpan($this->operationName)->getContext();

        $this->assertNull($context->getParentId());
    }

    /** @test */
    public function shouldAddConfiguredTagsToStartedSpanWhenSampled(): void
    {
        $this->sampler->expects($this->any())
            ->method('isSampled')
            ->willReturn([true, []]);

        $tags = [
            'bar' => 'a-value',
            'other.tag' => 'foo',
        ];

        $tracer = new Tracer(
            $this->serviceName,
            $this->reporter,
            $this->sampler,
            true,
            $this->logger,
            $this->scopeManager,
            TRACE_ID_HEADER,
            BAGGAGE_HEADER_PREFIX,
            DEBUG_ID_HEADER_KEY,
            $tags
        );

        $span = $tracer->startSpan('test-span');
        $spanTags = $span->getTags();

        foreach ($tags as $name => $value) {
            $this->assertArrayHasKey($name, $spanTags, "Tag '$name' should be set on span");
            $this->assertEquals($value, $spanTags[$name]->value, "Tag '$name' should have configured value");
        }
    }

    /** @test */
    public function shouldAddNoConfiguredTagsToStartedSpanWhenNotSampled(): void
    {
        $this->sampler->expects($this->any())
            ->method('isSampled')
            ->willReturn([false, []]);

        $tags = [
            'bar' => 'a-value',
            'other.tag' => 'foo',
        ];

        $tracer = new Tracer(
            $this->serviceName,
            $this->reporter,
            $this->sampler,
            true,
            $this->logger,
            $this->scopeManager,
            TRACE_ID_HEADER,
            BAGGAGE_HEADER_PREFIX,
            DEBUG_ID_HEADER_KEY,
            $tags
        );

        $span = $tracer->startSpan('test-span');

        $this->assertEquals([], $span->getTags(), 'No tags should be set when not sampled');
    }

    /** @test */
    public function shouldThrowExceptionOnInvalidFormat(): void
    {
        $spanContext = new SpanContext(0, 0, 0, 0);
        $carrier = [];

        $this->expectException(UnsupportedFormatException::class);
        $this->expectExceptionMessage('The format "bad-format" is not supported.');

        $this->tracer->inject($spanContext, 'bad-format', $carrier);
        $this->assertSame([], $carrier);
    }

    /** @test */
    public function shouldNotThrowExceptionOnInvalidContext(): void
    {
        $spanContext = new NoopSpanContext();
        $carrier = [];

        $this->tracer->inject($spanContext, ZIPKIN_SPAN_FORMAT, $carrier);
        $this->assertSame([], $carrier);
    }

    /** @test */
    public function shouldInjectSpanContextToCarrier(): void
    {
        $spanContext = new SpanContext(0, 0, 0, 0);
        $carrier = [];

        $this->tracer->inject($spanContext, TEXT_MAP, $carrier);

        $this->assertCount(1, $carrier);
        $this->assertEquals('0000000000000000:0:0:0', $carrier[TRACE_ID_HEADER]);
    }

    /** @test */
    public function shouldThrowExceptionOnExtractInvalidFormat(): void
    {
        $this->expectException(UnsupportedFormatException::class);
        $this->expectExceptionMessage('The format "bad-format" is not supported.');

        $this->tracer->extract('bad-format', []);
    }

    /** @test */
    public function shouldNotThrowExceptionOnExtractFromMalformedState(): void
    {
        $this->assertNull($this->tracer->extract(TEXT_MAP, ['uber-trace-id' => '']));
    }

    /** @test */
    public function shouldExtractSpanContextFromCarrier(): void
    {
        $carrier = ['uber-trace-id' => '32834e4115071776:f7802330248418d:f123456789012345:1'];

        $this->assertInstanceOf(SpanContext::class, $this->tracer->extract(TEXT_MAP, $carrier));
    }

    public function testGetScopeManager()
    {
        $this->assertEquals($this->scopeManager, $this->tracer->getScopeManager());
    }

    public function testGetActiveSpan(): void
    {
        $span = $this->createMock(Span::class);
        $scope = $this->createMock(Scope::class);
        $scope->expects($this->once())->method('getSpan')->willReturn($span);

        $this->scopeManager->expects($this->once())->method('getActive')->willReturn($scope);

        $this->assertEquals($span, $this->tracer->getActiveSpan());
    }

    public function testGetActiveSpanNull(): void
    {
        $this->scopeManager->expects($this->once())->method('getActive')->willReturn(null);

        $this->assertEquals(null, $this->tracer->getActiveSpan());
    }

    public function testFlush(): void
    {
        $this->reporter->expects($this->once())->method('close');

        $this->tracer->flush();
    }

    /** @test */
    public function shouldHandleEmptyHostName(): void
    {
        $tracer = new \ReflectionClass(Tracer::class);

        $getHostByName = $tracer->getMethod('getHostByName');
        $getHostByName->setAccessible(true);

        $stub = $this->getMockBuilder(Tracer::class)
            ->disableOriginalConstructor()
            ->getMockForAbstractClass();

        $logger = $tracer->getProperty('logger');
        $logger->setAccessible(true);
        $logger->setValue($stub, $this->logger);

        $this->assertEquals('127.0.0.1', $getHostByName->invokeArgs($stub, [null]));
    }
}
