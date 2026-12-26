<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Twig;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Node;

/** @internal The local variable belongs to one call to doDisplay(), including nested renders of the same template. */
#[YieldReady]
final class TemplateTracingNode extends Node
{
    public function __construct(Node $original, private readonly bool $start)
    {
        parent::__construct(['original' => $original]);
    }

    public function compile(Compiler $compiler): void
    {
        if ($this->start) {
            $compiler
                ->write('$__tracewayRender = $this->extensions[')
                ->repr(OpenTelemetryTwigExtension::class)
                ->raw("]->startTemplate(\$this->getTemplateName());\n")
                ->write("try {\n")
                ->indent()
                ->subcompile($this->getNode('original'));

            return;
        }

        $compiler
            ->subcompile($this->getNode('original'))
            ->outdent()
            ->write("} catch (\\Throwable \$__tracewayError) {\n")
            ->indent()
            ->write("\$__tracewayRender?->markAbandoned(\$__tracewayError);\n")
            ->write("throw \$__tracewayError;\n")
            ->outdent()
            ->write("} finally {\n")
            ->indent()
            ->write("\$__tracewayRender?->end();\n")
            ->outdent()
            ->write("}\n");
    }
}
