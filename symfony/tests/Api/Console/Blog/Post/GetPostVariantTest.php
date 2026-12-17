<?php

namespace App\Tests\Api\Console\Blog\Post;

use App\Api\Console\Controller\PostsController;
use App\Service\Post\Content\PostContentConverter;
use App\Tests\Case\ApiTestCase;
use App\Tests\Factory\BlogFactory;
use App\Tests\Factory\LanguageFactory;
use App\Tests\Factory\PostFactory;
use App\Tests\Factory\PostVariantFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(PostsController::class)]
#[CoversClass(PostContentConverter::class)]
class GetPostVariantTest extends ApiTestCase
{
    private const string JSON = '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"Hello "},{"type":"text","marks":[{"type":"strong"}],"text":"world"}]}]}';

    /**
     * @return iterable<string, array{0: string|null, 1: string, 2: string}>
     */
    public static function formatProvider(): iterable
    {
        yield 'default (markdown)' => [null, 'markdown', "Hello **world**\n\n"];
        yield 'markdown' => ['markdown', 'markdown', "Hello **world**\n\n"];
        yield 'html' => ['html', 'html', '<p>Hello <strong>world</strong></p>'];
        yield 'json' => ['json', 'json', self::JSON];
    }

    #[DataProvider('formatProvider')]
    public function test_get_variant_in_format(?string $format, string $expectedFormat, string $expectedContent): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        $variant = PostVariantFactory::createOneFor($post, [
            'language' => $language,
            'content_unsaved' => self::JSON,
            'document_version' => 3,
        ]);

        $query = $format === null ? '' : "?format=$format";
        $this->consoleBlogApi('GET', $blog, "/post/{$post->getId()}/variant$query", user: $user);

        $this->assertResponseIsSuccessful();
        $json = $this->getJson();

        $variantJson = $json['variant'];
        $this->assertIsArray($variantJson);
        $this->assertSame($variant->getId(), $variantJson['id']);
        $this->assertSame($language->getId(), $variantJson['language_id']);

        $this->assertSame([
            'format' => $expectedFormat,
            'content' => $expectedContent,
            'version' => 3,
        ], $json['document']);
    }

    public function test_get_invalid_format(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        PostVariantFactory::createOneFor($post, ['language' => $language]);

        $this->consoleBlogApi('GET', $blog, "/post/{$post->getId()}/variant?format=docx", user: $user);

        $this->assertResponseStatusCodeSame(422);
    }

    public function test_get_by_language_id(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $primary = LanguageFactory::createOnePrimaryFor($blog);
        $secondary = LanguageFactory::createOneFor($blog);
        $post = PostFactory::createOneFor($blog);
        PostVariantFactory::createOneFor($post, ['language' => $primary, 'content_unsaved' => self::JSON]);
        $secondaryVariant = PostVariantFactory::createOneFor($post, [
            'language' => $secondary,
            'content_unsaved' => '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"Hola"}]}]}',
        ]);

        $this->consoleBlogApi(
            'GET',
            $blog,
            "/post/{$post->getId()}/variant?language_id={$secondary->getId()}",
            user: $user,
        );

        $this->assertResponseIsSuccessful();
        $json = $this->getJson();
        $this->assertSame($secondaryVariant->getId(), $json['variant']['id']); // @phpstan-ignore offsetAccess.nonOffsetAccessible
        $this->assertSame("Hola\n\n", $json['document']['content']); // @phpstan-ignore offsetAccess.nonOffsetAccessible
    }

    public function test_get_unknown_language(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        PostVariantFactory::createOneFor($post, ['language' => $language]);

        $this->consoleBlogApi('GET', $blog, "/post/{$post->getId()}/variant?language_id=999999", user: $user);

        $this->assertResponseFailed(422, 'Language not found');
    }

    public function test_get_variant_not_found(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);

        $this->consoleBlogApi('GET', $blog, "/post/{$post->getId()}/variant", user: $user);

        $this->assertResponseFailed(404, 'Variant not found');
    }
}
