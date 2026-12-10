<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\OpenApi\Attributes\PathParameterExample;
use Tests\Fixtures\Models\Post;

/**
 * Fixture controller declaring path parameter examples.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class PathParameterExampleController
{
    /**
     * Return a version a pattern constrains, declaring its example.
     *
     * @param  string  $value
     * @return string
     */
    #[PathParameterExample('value', 'v2')]
    public function version(string $value): string
    {
        return $value;
    }

    /**
     * Return a post an explicit binder resolves, declaring its example.
     *
     * @param  \Tests\Fixtures\Models\Post  $blogPost
     * @return \Tests\Fixtures\Models\Post
     */
    #[PathParameterExample('blog_post', 'hello-world')]
    public function post(Post $blogPost): Post
    {
        return $blogPost;
    }

    /**
     * Show a page of a document, declaring an example of each parameter.
     *
     * @return void
     */
    #[PathParameterExample('document', 'annual-report')]
    #[PathParameterExample('page', 2)]
    public function page(): void {}

    /**
     * Declare an example of a parameter named outside ASCII.
     *
     * @return void
     */
    #[PathParameterExample('café', 'le-procope')]
    public function cafe(): void {}

    /**
     * Declare an example named after braced text the router does not read as
     * a parameter.
     *
     * @return void
     */
    #[PathParameterExample('page-number', 2)]
    public function literal(): void {}

    /**
     * Declare an example of a parameter its route's path does not have.
     *
     * @return void
     */
    #[PathParameterExample('account', 'acme')]
    public function hosted(): void {}

    /**
     * Declare one parameter's example twice.
     *
     * @return void
     */
    #[PathParameterExample('value', 'v1')]
    #[PathParameterExample('value', 'v2')]
    public function duplicated(): void {}
}
