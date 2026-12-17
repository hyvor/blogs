<?php

namespace App\Tests\Api\Console\Blog\Post;

use App\Api\Console\Controller\PostsController;
use App\Entity\Enum\BlogHostingAt;
use App\Entity\Enum\PostVariantStatus;
use App\Entity\Enum\RedirectType;
use App\Entity\Enum\UserStatus;
use App\Entity\Redirect;
use App\Service\Post\Content\PostContentConverter;
use App\Service\Post\Content\Validation\ProsemirrorJson;
use App\Service\Post\Content\Validation\ProsemirrorJsonValidator;
use App\Service\Post\Event\PostVariantUpdatedEvent;
use App\Service\Post\PostService;
use App\Service\Post\Suggestion\PostSuggestionContentChecker;
use App\Service\Redirect\Event\RedirectChangedEvent;
use App\Tests\Case\ApiTestCase;
use App\Tests\Factory\BlogFactory;
use App\Tests\Factory\LanguageFactory;
use App\Tests\Factory\PostFactory;
use App\Tests\Factory\PostVariantFactory;
use App\Tests\Factory\RouteFactory;
use App\Tests\Factory\UserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

use function Zenstruck\Foundry\Persistence\refresh;

#[CoversClass(PostsController::class)]
#[CoversClass(PostService::class)]
#[CoversClass(ProsemirrorJson::class)]
#[CoversClass(ProsemirrorJsonValidator::class)]
#[CoversClass(PostSuggestionContentChecker::class)]
#[CoversClass(PostVariantUpdatedEvent::class)]
#[CoversClass(PostContentConverter::class)]
class UpdatePostVariantTest extends ApiTestCase
{
    private const string CONTENT_JSON = '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"Hello "},{"type":"text","marks":[{"type":"strong"}],"text":"world"}]}]}';

    public function test_when_language_not_found(): void
    {
        $blog = BlogFactory::createOneWithPrimaryLanguage();
        $user = UserFactory::createOne(['blog' => $blog]);
        $post = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne(['post' => $post, 'language' => $blog->getLanguages()->first()]);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => 9999, // Non-existent language ID
        ], user: $user);

        $this->assertResponseFailed(422, 'Language not found');
    }

    public function test_when_variant_not_found(): void
    {
        $blog = BlogFactory::createOneWithPrimaryLanguage();
        $user = UserFactory::createOne(['blog' => $blog]);
        $post = PostFactory::createOne(['blog' => $blog]);
        // No variant created for this post
        $language = $blog->getLanguages()->first();
        $this->assertNotFalse($language);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
        ], user: $user);

        $this->assertResponseFailed(404, 'Variant not found');
    }

    public function test_updates_variant_fields(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-update']);
        $user = UserFactory::createOne(['blog' => $blog]);
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne(['post' => $post, 'language' => $language, 'status' => PostVariantStatus::DRAFT, 'slug' => null]);


        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
            'title' => 'Hello World',
            'description' => 'A description',
            'slug' => 'hello-world',
            'seo_primary_keyword' => 'hello',
            'seo_secondary_keywords' => ['world', 'test'],
        ], user: $user);

        $this->assertResponseIsSuccessful();
        $json = $this->getJson();

        $this->assertSame($language->getId(), $json['language_id']);
        $this->assertSame('Hello World', $json['title']);
        $this->assertSame('A description', $json['description']);
        $this->assertSame('hello-world', $json['slug']);
        $this->assertSame('hello', $json['seo_primary_keyword']);
        $this->assertSame(['world', 'test'], $json['seo_secondary_keywords']);

        $this->getEd()->assertDispatched(PostVariantUpdatedEvent::class);
    }

    public function test_clears_seo_primary_keyword(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-seo']);
        $user = UserFactory::createOne(['blog' => $blog, 'status' => UserStatus::ACTIVE]);
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne([
            'post' => $post,
            'language' => $language,
            'status' => PostVariantStatus::DRAFT,
            'seo_primary_keyword' => 'my-post-title',
        ]);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
            'seo_primary_keyword' => null,
        ], user: $user);

        $this->assertResponseIsSuccessful();
        $json = $this->getJson();

        $this->assertNull($json['seo_primary_keyword']);
    }

    public function test_fails_if_slug_already_taken(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-slug-taken']);
        $user = UserFactory::createOne(['blog' => $blog, 'status' => UserStatus::ACTIVE]);
        $language = LanguageFactory::createOnePrimaryFor($blog);

        $post1 = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne(['post' => $post1, 'language' => $language, 'slug' => 'existing-slug']);

        $post2 = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne(['post' => $post2, 'language' => $language, 'slug' => null]);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post2->getId() . '/variant', [
            'language_id' => $language->getId(),
            'slug' => 'existing-slug',
        ], user: $user);

        $this->assertResponseFailed(422, 'Slug has already been taken');
    }

    public function test_fails_if_slug_has_invalid_characters(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-slug-invalid']);
        $user = UserFactory::createOne(['blog' => $blog, 'status' => UserStatus::ACTIVE]);
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne(['post' => $post, 'language' => $language]);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
            'slug' => 'invalid/slug',
        ], user: $user);

        $this->assertResponseFailed(422, 'Slug cannot contain /');
    }

    public function test_creates_redirect_on_slug_change(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-redirect', 'hosting_at' => BlogHostingAt::SUBDOMAIN]);
        $user = UserFactory::createOne(['blog' => $blog, 'status' => UserStatus::ACTIVE]);
        $language = LanguageFactory::createOnePrimaryFor($blog);
        RouteFactory::createDefaultsFor($blog);

        $post = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne(['post' => $post, 'language' => $language, 'slug' => 'old-slug', 'status' => PostVariantStatus::PUBLISHED]);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
            'slug' => 'new-slug',
            'redirect_on_slug_change' => true,
        ], user: $user);

        $this->assertResponseIsSuccessful();

        $redirect = $this->getEm()->getRepository(Redirect::class)->findOneBy([
            'blog' => $blog,
            'path' => '/old-slug',
        ]);
        $this->assertNotNull($redirect);
        $this->assertSame('/new-slug', $redirect->getTo());
        $this->assertSame(RedirectType::PERMANENT, $redirect->getType());

        $this->getEd()->assertDispatched(PostVariantUpdatedEvent::class);
        $this->getEd()->assertDispatched(RedirectChangedEvent::class);
    }

    public function test_updates_non_draft_attributes(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-update-non-draft']);
        $user = UserFactory::createOne(['blog' => $blog, 'status' => UserStatus::ACTIVE]);
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOne(['blog' => $blog]);
        $variant = PostVariantFactory::createOne(['post' => $post, 'language' => $language, 'status' => PostVariantStatus::PUBLISHED]);

        $publishedAt = new \DateTimeImmutable()->modify('+1 day');
        $contentUpdatedAt = new \DateTimeImmutable()->modify('+2 days');

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
            'published_at' => $publishedAt->getTimestamp(),
            'content_updated_at' => $contentUpdatedAt->getTimestamp(),
        ], user: $user);

        $this->assertResponseIsSuccessful();
        $json = $this->getJson();

        $this->assertSame($publishedAt->getTimestamp(), $json['published_at']);
        $this->assertSame($contentUpdatedAt->getTimestamp(), $json['content_updated_at']);

        refresh($variant);
        $this->assertSame($publishedAt->getTimestamp(), $variant->getPublishedAt()?->getTimestamp());
        $this->assertSame($contentUpdatedAt->getTimestamp(), $variant->getContentUpdatedAt()?->getTimestamp());
    }

    public function test_fails_when_content_updated_at_is_set_when_published_at_is_null(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-content-updated-at-unpublished']);
        $user = UserFactory::createOne(['blog' => $blog, 'status' => UserStatus::ACTIVE]);
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne(['post' => $post, 'language' => $language, 'status' => PostVariantStatus::DRAFT]);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
            'content_updated_at' => (new \DateTimeImmutable())->getTimestamp(),
        ], user: $user);

        $this->assertResponseFailed(422, 'Cannot set content_updated_at for unpublished post');
    }

    public function test_fails_when_content_updated_at_is_smaller_than_published_at(): void
    {
        $blog = BlogFactory::createOne(['subdomain' => 'post-variant-content-updated-at-too-early']);
        $user = UserFactory::createOne(['blog' => $blog, 'status' => UserStatus::ACTIVE]);
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $publishedAt = new \DateTimeImmutable();
        $post = PostFactory::createOne(['blog' => $blog]);
        PostVariantFactory::createOne([
            'post' => $post,
            'language' => $language,
            'status' => PostVariantStatus::PUBLISHED,
            'published_at' => $publishedAt,
        ]);

        $this->consoleBlogApi('PATCH', $blog, '/post/' . $post->getId() . '/variant', [
            'language_id' => $language->getId(),
            'content_updated_at' => $publishedAt->modify('-1 hour')->getTimestamp(),
        ], user: $user);

        $this->assertResponseFailed(422, 'Content updated time should be after published time');
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string, 2: string}>
     */
    public static function contentFormatProvider(): iterable
    {
        yield 'default (markdown)' => [
            null,
            "# Title\n\nSome *text*",
            '{"type":"doc","content":[{"type":"heading","attrs":{"level":1,"id":null,"suggestions":null},"content":[{"type":"text","text":"Title"}]},{"type":"paragraph","attrs":{"suggestions":null},"content":[{"type":"text","text":"Some "},{"type":"text","text":"text","marks":[{"type":"em"}]}]}]}',
        ];
        yield 'markdown' => [
            'markdown',
            "# Title\n\nSome *text*",
            '{"type":"doc","content":[{"type":"heading","attrs":{"level":1,"id":null,"suggestions":null},"content":[{"type":"text","text":"Title"}]},{"type":"paragraph","attrs":{"suggestions":null},"content":[{"type":"text","text":"Some "},{"type":"text","text":"text","marks":[{"type":"em"}]}]}]}',
        ];
        yield 'html' => [
            'html',
            '<h1>Title</h1><p>Some <em>text</em></p>',
            '{"type":"doc","content":[{"type":"heading","attrs":{"level":1,"id":"","suggestions":null},"content":[{"type":"text","text":"Title"}]},{"type":"paragraph","attrs":{"suggestions":null},"content":[{"type":"text","text":"Some "},{"type":"text","text":"text","marks":[{"type":"em"}]}]}]}',
        ];
        yield 'json' => [
            'json',
            '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"New"}]}]}',
            '{"type":"doc","content":[{"type":"paragraph","attrs":{"suggestions":null},"content":[{"type":"text","text":"New"}]}]}',
        ];
    }

    #[DataProvider('contentFormatProvider')]
    public function test_updates_content_in_format(?string $format, string $content, string $expectedJson): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        $variant = PostVariantFactory::createOneFor($post, [
            'language' => $language,
            'content_unsaved' => self::CONTENT_JSON,
            'document_version' => 3,
        ]);

        $payload = [
            'language_id' => $language->getId(),
            'content' => $content,
        ];
        if ($format !== null) {
            $payload['format'] = $format;
        }

        $this->consoleBlogApi('PATCH', $blog, "/post/{$post->getId()}/variant", $payload, user: $user);

        $this->assertResponseIsSuccessful();
        refresh($variant);
        $this->assertSame($expectedJson, $variant->getContentUnsaved());
        // a full replacement resets the collab document
        $this->assertSame(0, $variant->getDocumentVersion());
    }

    public function test_updates_content_with_other_fields(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        $variant = PostVariantFactory::createOneFor($post, [
            'language' => $language,
            'content_unsaved' => self::CONTENT_JSON,
            'title' => 'Old title',
        ]);

        $this->consoleBlogApi('PATCH', $blog, "/post/{$post->getId()}/variant", [
            'language_id' => $language->getId(),
            'content' => 'Updated',
            'title' => 'New title',
        ], user: $user);

        $this->assertResponseIsSuccessful();
        $this->assertSame('New title', $this->getJson()['title']);
        refresh($variant);
        $this->assertSame(
            '{"type":"doc","content":[{"type":"paragraph","attrs":{"suggestions":null},"content":[{"type":"text","text":"Updated"}]}]}',
            $variant->getContentUnsaved(),
        );
        $this->assertSame('New title', $variant->getTitle());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function invalidContentProvider(): iterable
    {
        yield 'json: invalid node type' => ['json', '{"type":"nope"}'];
        yield 'json: malformed' => ['json', '{"type":'];
    }

    #[DataProvider('invalidContentProvider')]
    public function test_fails_on_invalid_content(string $format, string $content): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        $variant = PostVariantFactory::createOneFor($post, [
            'language' => $language,
            'content_unsaved' => self::CONTENT_JSON,
        ]);

        $this->consoleBlogApi('PATCH', $blog, "/post/{$post->getId()}/variant", [
            'language_id' => $language->getId(),
            'format' => $format,
            'content' => $content,
        ], user: $user);

        $this->assertResponseStatusCodeSame(422);
        refresh($variant);
        $this->assertSame(self::CONTENT_JSON, $variant->getContentUnsaved());
    }

    public function test_fails_on_invalid_format(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        PostVariantFactory::createOneFor($post, ['language' => $language]);

        $this->consoleBlogApi('PATCH', $blog, "/post/{$post->getId()}/variant", [
            'language_id' => $language->getId(),
            'format' => 'docx',
            'content' => 'x',
        ], user: $user);

        $this->assertResponseStatusCodeSame(422);
    }

    public function test_base_version_conflict_updates_nothing(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        $variant = PostVariantFactory::createOneFor($post, [
            'language' => $language,
            'content_unsaved' => self::CONTENT_JSON,
            'document_version' => 3,
            'title' => 'Old title',
        ]);

        $this->consoleBlogApi('PATCH', $blog, "/post/{$post->getId()}/variant", [
            'language_id' => $language->getId(),
            'content' => 'x',
            'title' => 'Should not apply',
            'base_version' => 2,
        ], user: $user);

        $this->assertResponseStatusCodeSame(409);
        $this->assertSame('version_mismatch', $this->getJson()['message']);
        refresh($variant);
        $this->assertSame(self::CONTENT_JSON, $variant->getContentUnsaved());
        $this->assertSame('Old title', $variant->getTitle());
        $this->assertSame(3, $variant->getDocumentVersion());
    }

    public function test_base_version_match_updates_content(): void
    {
        [$blog, $user] = BlogFactory::createOneWithUser();
        $language = LanguageFactory::createOnePrimaryFor($blog);
        $post = PostFactory::createOneFor($blog);
        $variant = PostVariantFactory::createOneFor($post, [
            'language' => $language,
            'content_unsaved' => self::CONTENT_JSON,
            'document_version' => 3,
        ]);

        $this->consoleBlogApi('PATCH', $blog, "/post/{$post->getId()}/variant", [
            'language_id' => $language->getId(),
            'content' => 'matched',
            'base_version' => 3,
        ], user: $user);

        $this->assertResponseIsSuccessful();
        refresh($variant);
        $this->assertSame(
            '{"type":"doc","content":[{"type":"paragraph","attrs":{"suggestions":null},"content":[{"type":"text","text":"matched"}]}]}',
            $variant->getContentUnsaved(),
        );
        $this->assertSame(0, $variant->getDocumentVersion());
    }

}
