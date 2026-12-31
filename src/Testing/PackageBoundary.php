<?php

namespace Inova\NovaAdmin\Testing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Inova\NovaAdmin\Concerns\SyncsUrlRules;
use Inova\NovaAdmin\Facades\UrlGovernance;
use Inova\NovaAdmin\Models\UrlRule;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

/** 只在宿主 PHPUnit 中运行。静态解析代码，不加载宿主类、配置或数据库。 */
final class PackageBoundary
{
    private Parser $parser;

    private NodeFinder $finder;

    /** @var array<string,string> 方法体、长列表的内容指纹 => 包内来源 */
    private array $originals = [];

    private function __construct(private bool $rewrite)
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
        $this->finder = new NodeFinder;
    }

    /** @return list<string> */
    public static function violations(string $root): array
    {
        $manifest = json_decode(file_get_contents($root.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $scan = new self(isset($manifest['require']['inova/nova-rewrite']));
        $packages = $scan->rewrite ? ['nova-admin', 'nova-rewrite'] : ['nova-admin'];
        $files = (new Finder)->files()->name('*.php')->in([$root.'/app', $root.'/routes']);
        foreach ($packages as $package) {
            $dir = $root.'/vendor/inova/'.$package;
            $sources = (new Finder)->files()->name('*.php')->exclude('Testing')->in($dir.'/src');
            if (is_file($dir.'/config/'.$package.'.php')) {
                $sources->append([$dir.'/config/'.$package.'.php']);
            }
            foreach ($sources as $file) {
                $scan->inspect($file->getPathname(), 'inova/'.$package.'/'.substr($file->getPathname(), strlen($dir) + 1), true);
            }
            if (is_file($root.'/config/'.$package.'.php')) {
                $files->append([$root.'/config/'.$package.'.php']);
            }
        }

        $issues = [];
        foreach ($files as $file) {
            $path = $file->getPathname();
            array_push($issues, ...$scan->inspect($path, substr($path, strlen($root) + 1), false));
        }

        $view = 'resources/views/errors/500.blade.php';
        $markup = static fn (string $file) => trim(preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents($file)));
        if (is_file($root.'/'.$view) && $markup($root.'/'.$view) === $markup(dirname(__DIR__, 2).'/resources/fallback/errors/500.blade.php')) {
            $issues[] = $view.':1 删除重复的 500 页，直接使用 nova-admin 默认视图';
        }
        sort($issues);

        return $issues;
    }

    /** @return list<string> */
    private function inspect(string $path, string $label, bool $index): array
    {
        try {
            $nodes = $this->parser->parse(file_get_contents($path));
        } catch (\PhpParser\Error $e) {
            throw new \RuntimeException($label.': '.$e->getMessage(), previous: $e);
        }
        $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes);
        $issues = [];
        $tokens = $this->parser->getTokens();
        $candidates = $this->finder->find($nodes, static fn (Node $n) =>
            $n instanceof Stmt\ClassMethod || $n instanceof Stmt\Function_ || $n instanceof Expr\Array_
            || (! $index && ($n instanceof Stmt\ClassLike || $n instanceof Expr\StaticCall || $n instanceof Expr\MethodCall))
        );
        foreach ($candidates as $node) {
            $where = $label.':'.$node->getStartLine();
            // 忽略方法名、格式和注释。排除常见短语句与短配置，避免把框架惯用写法判为复制。
            $body = match (true) {
                $node instanceof Stmt\ClassMethod, $node instanceof Stmt\Function_ => $node->stmts,
                $node instanceof Expr\Array_ && count($node->items) >= 10 => [$node],
                default => null,
            };
            if ($body) {
                $parts = [];
                $end = end($body)->getEndTokenPos();
                for ($i = $body[0]->getStartTokenPos(); $i <= $end; $i++) {
                    if (! $tokens[$i]->isIgnorable()) {
                        $parts[] = $tokens[$i]->text;
                    }
                }
                if (count($parts) >= 50 || $node instanceof Expr\Array_) {
                    $key = hash('sha256', serialize($parts));
                    if ($index) {
                        $this->originals[$key] = $where;
                    } elseif (isset($this->originals[$key])) {
                        $issues[] = $where.' 请直接复用 '.$this->originals[$key].'，不要复制包内实现或默认列表';
                    }
                }
            }

            if (! $index) {
                $message = match (true) {
                    $node instanceof Stmt\ClassLike => $this->classIssue($node),
                    $node instanceof Expr\StaticCall, $node instanceof Expr\MethodCall => $this->callIssue($node),
                    default => null,
                };
                if ($message !== null) {
                    $issues[] = $where.' '.$message;
                }
            }
        }

        return $issues;
    }

    private function classIssue(Stmt\ClassLike $node): ?string
    {
        $name = (string) $node->name;
        if ($this->rewrite && $node instanceof Stmt\Enum_ && $node->scalarType?->toString() === 'string'
            && in_array($name, ['ArticleStatus', 'WorkStatus'], true)
            && $this->finder->findFirst($node->stmts, static fn (Node $n) => $n instanceof Stmt\EnumCase
                && $n->expr instanceof String_ && in_array($n->expr->value, ['pending', 'rejected', 'draft', 'published', 'archived'], true))) {
            return '请使用 Inova\\NovaRewrite\\Enums\\'.$name;
        }
        if (! $node instanceof Stmt\Class_) {
            return null;
        }
        $parent = (string) $node->extends;
        if (! $node->stmts && (str_starts_with($parent, 'Inova\\NovaAdmin\\')
            || ($this->rewrite && str_starts_with($parent, 'Inova\\NovaRewrite\\')))) {
            return '删除空壳子类，直接使用 '.$parent;
        }
        if ($parent === Model::class && $node->getMethod('urlGovernancePath')
            && ! $this->finder->findFirst($node->getTraitUses(),
                static fn (Node $n) => $n instanceof Name && $n->toString() === SyncsUrlRules::class)) {
            return '公开模型请挂载 SyncsUrlRules，统一处理改址、下线与删除';
        }

        if ($this->rewrite) {
            return $this->wrapperIssue($node);
        }

        return null;
    }

    /** 只识别已收口的转发形式，站点自行扩展的同名方法仍可保留。 */
    private function wrapperIssue(Stmt\Class_ $node): ?string
    {
        $normalize = $node->getMethod('normalizeUrl')?->stmts;
        if ($normalize) {
            $last = end($normalize);
            $call = $last instanceof Stmt\Return_ ? $last->expr : null;
            // 允许宿主先按站点协议改写地址，仅拦截直传和旧的 trim + 判空包装。
            $plain = count($normalize) === 1;
            if (count($normalize) === 3 && $normalize[0] instanceof Stmt\Expression && $normalize[1] instanceof Stmt\If_) {
                $assign = $normalize[0]->expr;
                $plain = $assign instanceof Expr\Assign && $assign->expr instanceof Expr\FuncCall
                    && $assign->expr->name instanceof Name && $assign->expr->name->toString() === 'trim'
                    && $normalize[1]->cond instanceof Expr\BinaryOp\Identical
                    && $normalize[1]->cond->right instanceof String_ && $normalize[1]->cond->right->value === '';
            }
            if ($plain && $call instanceof Expr\StaticCall && $call->class instanceof Name
                && $call->class->toString() === 'Inova\NovaRewrite\Support\UrlNormalizer'
                && $call->name instanceof Node\Identifier && $call->name->toString() === 'normalize'
                && ($call->args[0]->value ?? null) instanceof Expr\Variable) {
                return '直接调用 UrlNormalizer::normalize，避免重复封装 normalizeUrl';
            }
        }

        $target = match ((string) $node->name) {
            'HtmlCleaner' => 'Inova\NovaRewrite\Pipeline\HtmlAssembler',
            'StockImageProcessor' => 'Inova\NovaRewrite\Collect\StockImageProcessor',
            'TextTools' => 'Inova\NovaRewrite\Gates\TextTools',
            default => null,
        };
        if (! $target || ! $this->finder->findFirst($node, static fn (Node $n) => $n instanceof Name && $n->toString() === $target)) {
            return null;
        }
        $forwarded = false;
        foreach ($node->getMethods() as $method) {
            if ($method->name->toString() === '__construct') {
                continue;
            }
            $forwarded = true;
            $body = $method->stmts ?? [];
            $last = array_pop($body);
            $call = $last instanceof Stmt\Return_ ? $last->expr : null;
            if ($call instanceof Expr\ArrayDimFetch) {
                $call = $call->var;
            }
            if ($call instanceof Expr\StaticCall && $call->class instanceof Name && $call->class->toString() === $target && ! $body) {
                continue;
            }
            if (! $call instanceof Expr\MethodCall || ! $call->name instanceof Node\Identifier) {
                return null;
            }
            if ($call->name->toString() === 'clean' && ! $body) {
                foreach ($call->args as $arg) {
                    if (! $arg instanceof Node\Arg || ! $arg->value instanceof Expr\Variable) {
                        return null;
                    }
                }
                continue;
            }
            if ($call->name->toString() !== 'processBinary') {
                return null;
            }
            foreach ($body as $statement) {
                if (! $statement instanceof Stmt\Expression || ! $statement->expr instanceof Expr\Assign) {
                    return null;
                }
            }
        }

        return $forwarded ? '删除纯转发包装，直接使用 '.$target : null;
    }

    private function callIssue(Expr\StaticCall|Expr\MethodCall $call): ?string
    {
        if (! $call->name instanceof Node\Identifier || $call->isFirstClassCallable()) {
            return null;
        }
        $method = $call->name->toString();
        $class = $call instanceof Expr\StaticCall && $call->class instanceof Name ? $call->class->toString() : null;
        $arg = $call->args[0]->value ?? null;
        $key = $arg instanceof String_ ? $arg->value : null;
        if ($class === DB::class && $method === 'table' && in_array($key, ['article_redirects', 'article_path_redirects', 'article_gones'], true)) {
            return "旧表 {$key} 已停用，请通过 UrlGovernance 读写 URL 规则";
        }
        if ($class === View::class && $method === 'share' && $key === 'errors') {
            $bag = $call->args[1]->value ?? null;
            if ($bag instanceof Expr\New_ && $bag->class instanceof Name && $bag->class->toString() === ViewErrorBag::class) {
                return 'nova-admin 已共享 ViewErrorBag，无需再次注入';
            }
        }
        if ($class === DB::class && $method === 'table' && $key === 'url_rules') {
            return '请通过 UrlRule 或 UrlGovernance 访问 url_rules，避免绕过包内缓存失效';
        }
        if (in_array($method, ['create', 'updateOrCreate', 'update', 'delete', 'insert', 'upsert', 'destroy', 'where'], true)) {
            $root = $call;
            while ($root instanceof Expr\MethodCall) {
                $root = $root->var;
            }
            $rule = $root instanceof Expr\StaticCall && $root->class instanceof Name && $root->class->toString() === UrlRule::class;
            if ($rule && $method !== 'where') {
                return "请通过 UrlGovernance 写入或撤销规则，避免直接执行 UrlRule::{$method}";
            }
            if ($rule && in_array($key, ['source_path', 'target_path'], true)) {
                $operator = $call->args[1]->value ?? null;
                if (count($call->args) === 2 || ($operator instanceof String_ && $operator->value === '=')) {
                    return "请用 whereIn 和 UrlGovernance::pathVariants 匹配 {$key} 的历史变体";
                }
            }
        }
        if ($call instanceof Expr\StaticCall && in_array($method, ['saved', 'updated', 'deleted', 'created'], true) && $arg) {
            $write = $this->finder->findFirst($arg, static fn (Node $n) => $n instanceof Expr\StaticCall
                && $n->class instanceof Name && $n->class->toString() === UrlGovernance::class
                && $n->name instanceof Node\Identifier
                && in_array($n->name->toString(), ['removeSourceRules', 'removeRedirectsTargeting', 'saveRule', 'recordGone'], true));
            if ($write) {
                return "请交给 SyncsUrlRules，避免在 {$method} 中重复调用 {$write->name}";
            }
        }
        if ($this->rewrite && $method === 'update' && $arg instanceof Expr\Array_ && count($arg->items) === 1) {
            $column = $arg->items[0]->key ?? null;
            $value = $arg->items[0]->value ?? null;
            if ($column instanceof String_ && $column->value === 'went_live_at'
                && ! ($value instanceof Expr\ConstFetch && $value->name->toLowerString() === 'null')) {
                return '请使用 ScheduledPublication::claim 原子标记定时上线并清理旧规则';
            }
        }

        return null;
    }
}
