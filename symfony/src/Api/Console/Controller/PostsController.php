<?php

namespace App\Api\Console\Controller;

use App\Api\Console\Authorization\ConsoleApiAuthorizationListener;
use App\Api\Console\Authorization\MapBlogEntity;
use App\Api\Console\Authorization\Scope;
use App\Api\Console\Authorization\ScopeRequired;
use App\Api\Console\Input\Post\CheckPostSlugAvailableInput;
use App\Api\Console\Input\Post\CreatePostInput;
use App\Api\Console\Input\Post\CreatePostVariantInput;
use App\Api\Console\Input\Post\DeletePostVariantInput;
use App\Api\Console\Input\Post\GetPostsInput;
use App\Api\Console\Input\Post\GetPostVariantInput;
use App\Api\Console\Input\Post\PublishPostVariantInput;
use App\Api\Console\Input\Post\UpdatePostAuthorsInput;
use App\Api\Console\Input\Post\UpdatePostInput;
use App\Api\Console\Input\Post\UpdatePostTagsInput;
use App\Api\Console\Input\Post\UpdatePostVariantInput;
use App\Api\Console\Object\PostList\PostListObject;
use App\Api\Console\Object\PostList\PostListObjectFactory;
use App\Api\Console\Object\PostObject;
use App\Api\Console\Object\PostObjectFactory;
use App\Api\Console\Object\PostVariantObject;
use App\Entity\Enum\PostVariantStatus;
use App\Entity\Post;
use App\Service\Language\LanguageService;
use App\Service\Post\Content\PostContentConverter;
use App\Service\Post\Content\PostContentFormat;
use App\Service\Post\Content\PostContentService;
use App\Service\Post\Document\DocumentService;
use App\Service\Post\Document\Exception\SetContentUnsavedVersionMismatchException;
use Hyvor\Phrosemirror\Exception\PhrosemirrorException;
use League\CommonMark\Exception\CommonMarkException;
use App\Service\Post\PostService;
use App\Service\Post\PostSlugService;
use App\Service\Post\Suggestion\PostSuggestionContentChecker;
use App\Service\Tag\TagService;
use App\Service\User\UserService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

class PostsController
{
    public function __construct(
        private ConsoleApiAuthorizationListener $blogAuthListener,
        private PostService $postService,
        private PostSlugService $postSlugService,
        private LanguageService $languageService,
        private PostObjectFactory $postObjectFactory,
        private PostListObjectFactory $postListObjectFactory,
        private TagService $tagService,
        private UserService $userService,
        private PostSuggestionContentChecker $postSuggestionContentChecker,
        private PostContentConverter $contentConverter,
        private DocumentService $documentService,
    ) {}

    #[Route('/posts', methods: ['GET'])]
    #[ScopeRequired(Scope::POSTS_READ)]
    #[OA\Get(
        description: 'Returns the posts of the blog (not pages), filtered and paginated by the given parameters.',
        summary: 'List posts',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the list of posts.',
        content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: new Model(type: PostListObject::class))),
    )]
    public function list(
        #[MapQueryString] GetPostsInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        if ($input->language_id !== null) {
            $language = $this->languageService->getLanguageById($blog, $input->language_id);
            if ($language === null) {
                throw new NotFoundHttpException('Language not found');
            }
        } else {
            $language = $this->languageService->getPrimaryLanguage($blog);
        }

        $result = $this->postService->getPosts(
            $blog,
            $language,
            $input->status,
            $input->author_id,
            $input->tag_id,
            $input->start_timestamp,
            $input->end_timestamp,
            $input->search,
            $input->limit,
            $input->offset,
        );

        return new JsonResponse(array_map(
            fn($post) => $this->postListObjectFactory->create($post, $language),
            $result['posts'],
        ));
    }

    #[Route('/pages', methods: ['GET'])]
    #[ScopeRequired(Scope::POSTS_READ)]
    #[OA\Get(
        description: 'Returns the pages (posts marked as pages) of the blog.',
        summary: 'List pages',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the list of pages.',
        content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: new Model(type: PostListObject::class))),
    )]
    public function listPages(): JsonResponse
    {
        $blog = $this->blogAuthListener->getBlog();
        $language = $this->languageService->getPrimaryLanguage($blog);
        $pages = $this->postService->getPages($blog);

        return new JsonResponse(array_map(
            fn($post) => $this->postListObjectFactory->create($post, $language),
            $pages,
        ));
    }

    #[Route('/post', methods: ['POST'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Post(
        description: 'Creates a new post or page with a variant in the primary language.',
        summary: 'Create a post',
    )]
    #[OA\Response(
        response: 201,
        description: 'Returns the created post.',
        content: new Model(type: PostObject::class),
    )]
    public function create(
        #[MapRequestPayload] CreatePostInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $authors = [];
        $blogUser = $this->blogAuthListener->getBlogUser();
        if ($blogUser !== null) {
            $authors[] = $blogUser;
        }

        $post = $this->postService->createPost(
            $blog,
            authors: $authors,
            isPage: $input->is_page
        );

        return new JsonResponse($this->postObjectFactory->create($post, $blog), 201);
    }


    #[Route('/post/{id}', methods: ['PATCH'], requirements: ['id' => Requirement::DIGITS])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Patch(
        description: 'Updates the settings of a post that are shared across all languages.',
        summary: 'Update a post',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the updated post.',
        content: new Model(type: PostObject::class),
    )]
    public function update(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] UpdatePostInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();
        $data = [];

        if ($input->hasProperty('is_featured') && $input->is_featured !== null) {
            $data['is_featured'] = $input->is_featured;
        }
        if ($input->hasProperty('canonical_url')) {
            $data['canonical_url'] = $input->canonical_url;
        }
        if ($input->hasProperty('featured_image_url')) {
            $data['featured_image_url'] = $input->featured_image_url;
        }
        if ($input->hasProperty('code_head')) {
            $data['code_head'] = $input->code_head;
        }
        if ($input->hasProperty('code_foot')) {
            $data['code_foot'] = $input->code_foot;
        }

        if (!empty($data)) {
            $post = $this->postService->updatePost($post, $data);
        }

        return new JsonResponse($this->postObjectFactory->create($post, $blog));
    }

    #[Route('/post/{id}', methods: ['DELETE'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Delete(
        description: 'Permanently deletes a post and all of its variants.',
        summary: 'Delete a post',
    )]
    #[OA\Response(response: 200, description: 'The post was deleted.')]
    public function delete(#[MapBlogEntity] Post $post): JsonResponse
    {
        $this->postService->deletePost($post);
        return new JsonResponse();
    }

    #[Route('/post/{id}/variant', methods: ['POST'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Post(
        description: 'Creates the translation (variant) of a post for a language.',
        summary: 'Create a post variant',
    )]
    #[OA\Response(
        response: 201,
        description: 'Returns the created variant.',
        content: new Model(type: PostVariantObject::class),
    )]
    public function createVariant(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] CreatePostVariantInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $language = $this->languageService->getLanguageById($blog, $input->language_id);
        if ($language === null) {
            throw new UnprocessableEntityHttpException('Language not found');
        }

        $existingVariant = $this->postService->getPostVariantByPostAndLanguage($post, $language);
        if ($existingVariant !== null) {
            throw new UnprocessableEntityHttpException('Variant already exists');
        }

        $variant = $this->postService->createPostVariant($post, $language);

        return new JsonResponse($this->postObjectFactory->createVariant($variant), 201);
    }

    #[Route('/post/{id}/variant', methods: ['GET'], requirements: ['id' => Requirement::DIGITS])]
    #[ScopeRequired(Scope::POSTS_READ)]
    #[OA\Get(
        description: 'Returns a post variant with its working (draft) content in the requested format. Pass the returned `document.version` as `base_version` when updating to detect conflicts.',
        summary: 'Get a post variant',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the variant and its draft document.',
        content: new OA\JsonContent(properties: [new OA\Property(property: 'variant', ref: new Model(type: PostVariantObject::class)), new OA\Property(property: 'document', type: 'object', properties: [new OA\Property(property: 'format', ref: new Model(type: PostContentFormat::class)), new OA\Property(property: 'content', type: 'string'), new OA\Property(property: 'version', type: 'integer')])]),
    )]
    public function getPostVariant(
        #[MapBlogEntity] Post $post,
        #[MapQueryString] GetPostVariantInput $input = new GetPostVariantInput(),
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $language = $input->language_id !== null
            ? $this->languageService->getLanguageById($blog, $input->language_id)
            : $this->languageService->getPrimaryLanguage($blog);
        if ($language === null) {
            throw new UnprocessableEntityHttpException('Language not found');
        }

        $variant = $this->postService->getPostVariantByPostAndLanguage($post, $language);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        try {
            $content = $this->contentConverter->export(
                $variant->getContentUnsaved() ?? PostContentService::DEFAULT_CONTENT_JSON,
                $blog,
                $input->format,
            );
        } catch (PhrosemirrorException $e) { // @codeCoverageIgnoreStart
            throw new UnprocessableEntityHttpException('Stored content is invalid: ' . $e->getMessage());
        } // @codeCoverageIgnoreEnd

        return new JsonResponse([
            'variant' => $this->postObjectFactory->createVariant($variant),
            'document' => [
                'format' => $input->format->value,
                'content' => $content,
                'version' => $variant->getDocumentVersion(),
            ],
        ]);
    }

    #[Route('/post/{id}/variant', methods: ['PATCH'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Patch(
        description: 'Updates the draft content or settings of a post variant. Only the provided fields are updated. `content` replaces the whole draft document (it is not published). If `base_version` is set and the document has changed since, the request fails with 409 and nothing is updated.',
        summary: 'Update a post variant',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the updated variant.',
        content: new Model(type: PostVariantObject::class),
    )]
    public function updateVariant(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] UpdatePostVariantInput $input,
    ): JsonResponse
    {
        $blog = $this->blogAuthListener->getBlog();

        $language = $this->languageService->getLanguageById($blog, $input->language_id);
        if ($language === null) {
            throw new UnprocessableEntityHttpException('Language not found');
        }

        $variant = $this->postService->getPostVariantByPostAndLanguage($post, $language);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        $data = [];

        if ($input->slug !== null) {
            $invalidChar = $this->postSlugService->validateSlug($input->slug);
            if ($invalidChar !== null) {
                throw new UnprocessableEntityHttpException("Slug cannot contain $invalidChar");
            }

            $slugVariant = $this->postService->getPostVariantByLanguageAndSlug($language, $input->slug);
            if ($slugVariant !== null && $slugVariant->getId() !== $variant->getId()) {
                throw new UnprocessableEntityHttpException('Slug has already been taken by another post');
            }

            $data['slug'] = $input->slug;
        }

        if ($input->title !== null) {
            $data['title'] = $input->title;
        }

        if ($input->description !== null) {
            $data['description'] = $input->description;
        }

        if ($input->hasProperty('seo_primary_keyword')) {
            $data['seo_primary_keyword'] = $input->seo_primary_keyword;
        }

        if ($input->seo_secondary_keywords !== null) {
            $data['seo_secondary_keywords'] = $input->seo_secondary_keywords;
        }

        if ($input->seo_score !== null) {
            $data['seo_score'] = $input->seo_score;
        }

        if ($input->hasProperty('published_at')) {
            if ($variant->getStatus() === PostVariantStatus::DRAFT) {
                throw new UnprocessableEntityHttpException('Cannot set published_at for unpublished post');
            }

            $data['published_at'] = \DateTimeImmutable::createFromFormat('U', (string)$input->published_at) ?: null;
        }

        if ($input->hasProperty('content_updated_at')) {
            if ($variant->getStatus() === PostVariantStatus::DRAFT) {
                throw new UnprocessableEntityHttpException('Cannot set content_updated_at for unpublished post');
            }

            $publishedAt = $data['published_at'] ?? $variant->getPublishedAt();

            if (
                $publishedAt &&
                $input->content_updated_at !== null &&
                $publishedAt->getTimestamp() > $input->content_updated_at
            ) {
                throw new UnprocessableEntityHttpException('Content updated time should be after published time');
            }

            $data['content_updated_at'] = $input->content_updated_at !== null
                ? \DateTimeImmutable::createFromFormat('U', (string)$input->content_updated_at) ?: null
                : null;
        }

        $contentJson = null;
        if ($input->content !== null) {
            try {
                $contentJson = $this->contentConverter->import($input->content, $input->format);
            } catch (PhrosemirrorException | CommonMarkException $e) {
                throw new UnprocessableEntityHttpException(
                    'Invalid ' . $input->format->value . ' content: ' . $e->getMessage()
                );
            }
        }

        $redirectOnSlugChange = isset($data['slug']) && $input->redirect_on_slug_change;

        if ($redirectOnSlugChange && $variant->getStatus() === PostVariantStatus::DRAFT) {
            throw new UnprocessableEntityHttpException('Cannot redirect on slug change for draft variant');
        }

        // checked before anything is saved, so a conflict leaves the variant untouched
        if ($contentJson !== null) {
            try {
                $this->documentService->setContentUnsaved(
                    $variant,
                    $blog,
                    $contentJson,
                    $input->base_version ?? $variant->getDocumentVersion(),
                    force: $input->base_version === null,
                );
            } catch (SetContentUnsavedVersionMismatchException) {
                return new JsonResponse([
                    'message' => 'version_mismatch',
                    'message_full' => 'The content was changed after base_version. Fetch the latest content and retry.',
                ], 409);
            }
        }

        $variant = $this->postService->updatePostVariant($variant, $blog, $data, redirectOnSlugChange: $redirectOnSlugChange);

        return new JsonResponse($this->postObjectFactory->createVariant($variant));
    }

    #[Route('/post/{id}/variant/publish', methods: ['POST'])]
    #[ScopeRequired(Scope::POSTS_PUBLISH_OWN)]
    #[OA\Post(
        description: 'Publishes a post variant now, or schedules it for a future time.',
        summary: 'Publish a post variant',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the published variant.',
        content: new Model(type: PostVariantObject::class),
    )]
    public function publishVariant(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] PublishPostVariantInput $input,
    ): JsonResponse {
        $this->checkPublishPermission($post);

        $blog = $this->blogAuthListener->getBlog();

        $variant = $this->postService->getPostVariantByBlogAndId($blog, $input->post_variant_id);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        if ($variant->getStatus() !== PostVariantStatus::DRAFT) {
            throw new UnprocessableEntityHttpException('Post variant is already ' . $variant->getStatus()->value);
        }

        if ($variant->getContentUnsaved() === null) {
            throw new UnprocessableEntityHttpException('Cannot publish post variant with no content');
        }

        if ($this->postSuggestionContentChecker->hasPendingSuggestions($variant->getContentUnsaved())) {
            throw new UnprocessableEntityHttpException(
                'This post has unresolved suggestions or comments. Resolve them before publishing.',
            );
        }

        $variant = $this->postService->publishPostVariant(
            $blog,
            $variant,
            $input->publish_at ?
                \DateTimeImmutable::createFromTimestamp($input->publish_at) :
                null,
        );

        return new JsonResponse($this->postObjectFactory->createVariant($variant));
    }

    #[Route('/post/{id}/variant/update-content', methods: ['POST'])]
    #[ScopeRequired(Scope::POSTS_PUBLISH_OWN)]
    #[OA\Post(
        description: 'Copies the latest saved (draft) content of a published variant to its live content.',
        summary: 'Update the published content of a variant',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the updated variant.',
        content: new Model(type: PostVariantObject::class),
    )]
    public function updatePublishedVariantContent(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] PublishPostVariantInput $input,
    ): JsonResponse {
        $this->checkPublishPermission($post);

        $blog = $this->blogAuthListener->getBlog();

        $variant = $this->postService->getPostVariantByBlogAndId($blog, $input->post_variant_id);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        if (
            $variant->getStatus() !== PostVariantStatus::PUBLISHED &&
            $variant->getStatus() !== PostVariantStatus::SCHEDULED
        ) {
            throw new UnprocessableEntityHttpException('Post variant is not published or scheduled');
        }

        if ($variant->getContentUnsaved() === null) {
            throw new UnprocessableEntityHttpException('Cannot update post variant with no content');
        }

        if ($this->postSuggestionContentChecker->hasPendingSuggestions($variant->getContentUnsaved())) {
            throw new UnprocessableEntityHttpException(
                'This post has unresolved suggestions or comments. Resolve them before publishing.',
            );
        }

        $variant = $this->postService->updatePublishedPostVariantContent($blog, $variant);

        return new JsonResponse($this->postObjectFactory->createVariant($variant));
    }

    private function checkPublishPermission(Post $post): void
    {
        $blogUser = $this->blogAuthListener->getBlogUser();
        $isAuthor = $blogUser !== null && $post->getAuthors()->contains($blogUser);

        if (!$isAuthor) {
            $scopes = $this->blogAuthListener->getScopes();
            if (!in_array(Scope::POSTS_PUBLISH_ALL, $scopes, true)) {
                throw new AccessDeniedHttpException('You do not have permission to publish this post because you are not an author.');
            }
        }
    }

    #[Route('/post/{id}/variant/unpublish', methods: ['POST'])]
    #[ScopeRequired(Scope::POSTS_PUBLISH_OWN)]
    #[OA\Post(
        description: 'Reverts a published (or scheduled) post variant to a draft.',
        summary: 'Unpublish a post variant',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the unpublished variant.',
        content: new Model(type: PostVariantObject::class),
    )]
    public function unpublishVariant(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] PublishPostVariantInput $input,
    ): JsonResponse {
        $this->checkPublishPermission($post);

        $blog = $this->blogAuthListener->getBlog();

        $variant = $this->postService->getPostVariantByBlogAndId($blog, $input->post_variant_id);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        $variant = $this->postService->unpublishPostVariant($variant);

        return new JsonResponse($this->postObjectFactory->createVariant($variant));
    }

    #[Route('/post/{id}/variant', methods: ['DELETE'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Delete(
        description: 'Deletes the translation (variant) of a post for a language.',
        summary: 'Delete a post variant',
    )]
    #[OA\Response(response: 200, description: 'The variant was deleted.')]
    public function deleteVariant(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] DeletePostVariantInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $language = $this->languageService->getLanguageById($blog, $input->language_id);
        if ($language === null) {
            throw new UnprocessableEntityHttpException('Language not found');
        }

        if ($language->isPrimary()) {
            throw new UnprocessableEntityHttpException(
                'Primary language variant cannot be deleted. Delete the post instead',
            );
        }

        $variant = $this->postService->getPostVariantByPostAndLanguage($post, $language);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        $this->postService->deletePostVariant($variant);

        return new JsonResponse();
    }

    #[Route('/post/{id}/tags', methods: ['PATCH'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Patch(
        description: 'Replaces the tags of a post with the given list of tag IDs.',
        summary: 'Update the tags of a post',
    )]
    #[OA\Response(response: 200, description: 'The tags were updated.')]
    public function updateTags(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] UpdatePostTagsInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $tags = $this->tagService->getTagsByIds($blog, $input->ids);
        if (count($tags) !== count($input->ids)) {
            throw new UnprocessableEntityHttpException('Some tag IDs are invalid');
        }

        $this->postService->setPostTags($post, $tags);
        return new JsonResponse();
    }

    #[Route('/post/{id}/authors', methods: ['PATCH'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Patch(
        description: 'Replaces the authors of a post with the given list of user IDs.',
        summary: 'Update the authors of a post',
    )]
    #[OA\Response(response: 200, description: 'The authors were updated.')]
    public function updateAuthors(
        #[MapBlogEntity] Post $post,
        #[MapRequestPayload] UpdatePostAuthorsInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $users = $this->userService->getUsersByIds($blog, $input->ids);

        if (count($users) !== count($input->ids)) {
            throw new UnprocessableEntityHttpException('Some author IDs are invalid');
        }

        $this->postService->setPostAuthors($post, $users);

        return new JsonResponse();
    }

    #[Route('/post/{id}/slug-available', methods: ['GET'])]
    #[ScopeRequired(Scope::POSTS_READ)]
    #[OA\Get(
        description: 'Checks whether a slug can be used by the post.',
        summary: 'Check post slug availability',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns whether the slug is available.',
        content: new OA\JsonContent(properties: [new OA\Property(property: 'available', type: 'boolean')]),
    )]
    public function checkSlugAvailability(
        #[MapBlogEntity] Post $post,
        #[MapQueryString] CheckPostSlugAvailableInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $language = $this->languageService->getLanguageById($blog, $input->language_id);
        if ($language === null) {
            throw new NotFoundHttpException('Language not found');
        }

        $variant = $this->postService->getPostVariantByPostAndLanguage($post, $language);

        $slugVariant = $this->postService->getPostVariantByLanguageAndSlug($language, $input->slug);
        $available = $slugVariant === null || ($variant !== null && $slugVariant->getId() === $variant->getId());

        return new JsonResponse(['available' => $available]);
    }

    #[Route('/post/{id}/clone', methods: ['POST'])]
    #[ScopeRequired(Scope::POSTS_WRITE)]
    #[OA\Post(
        description: 'Creates a copy of a post with all of its variants as drafts.',
        summary: 'Clone a post',
    )]
    #[OA\Response(
        response: 201,
        description: 'Returns the cloned post.',
        content: new Model(type: PostObject::class),
    )]
    public function clone(#[MapBlogEntity] Post $post): JsonResponse
    {
        $blog = $this->blogAuthListener->getBlog();
        $clone = $this->postService->clonePost($post);
        return new JsonResponse($this->postObjectFactory->create($clone, $blog), 201);
    }
}
