<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Twig;

use Twig\Environment;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

/** @internal Only templates receive spans. Leave block and macro bodies untouched. */
final class TemplateTracingVisitor implements NodeVisitorInterface
{
    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            $node->setNode('display_start', new TemplateTracingNode($node->getNode('display_start'), true));
            $node->setNode('display_end', new TemplateTracingNode($node->getNode('display_end'), false));
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }
}
