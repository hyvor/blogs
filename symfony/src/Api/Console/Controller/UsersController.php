<?php

namespace App\Api\Console\Controller;

use App\Api\Console\Authorization\ConsoleApiAuthorizationListener;
use App\Api\Console\Authorization\MapBlogEntity;
use App\Api\Console\Authorization\Scope;
use App\Api\Console\Authorization\ScopeRequired;
use App\Api\Console\Input\User\CheckUserSlugAvailableInput;
use App\Api\Console\Input\User\CreateGuestUserInput;
use App\Api\Console\Input\User\CreateUserInput;
use App\Api\Console\Input\User\CreateUserVariantInput;
use App\Api\Console\Input\User\DeleteUserVariantInput;
use App\Api\Console\Input\User\GetUsersInput;
use App\Api\Console\Input\User\UpdateUserInput;
use App\Api\Console\Input\User\UpdateUserVariantInput;
use App\Api\Console\Object\UserObject;
use App\Api\Console\Object\UserObjectFactory;
use App\Api\Console\Object\UserVariantObject;
use App\Api\Console\Object\UserVariantObjectFactory;
use App\Entity\Enum\UserRole;
use App\Entity\User;
use App\Service\Billing\UsageService;
use App\Service\Integration\HyvorPost\HyvorPostService;
use App\Service\Language\LanguageService;
use App\Service\User\Exception\HyvorUserNotFoundException;
use App\Service\User\UserService;
use Hyvor\Internal\Bundle\Comms\CommsInterface;
use Hyvor\Internal\Bundle\Comms\Event\ToCore\Organization\VerifyMember;
use Hyvor\Internal\Bundle\Comms\Exception\CommsApiFailedException;
use Hyvor\Internal\InternalConfig;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;

class UsersController
{
    private const USERS_LIMIT_MESSAGE = 'You have reached the maximum number of users allowed per blog in your plan. Please upgrade your plan to add more users.';

    public function __construct(
        private ConsoleApiAuthorizationListener $blogAuthListener,
        private UserService $userService,
        private LanguageService $languageService,
        private UserObjectFactory $userObjectFactory,
        private UserVariantObjectFactory $userVariantObjectFactory,
        private UsageService $usageService,
        private CommsInterface $comms,
        private InternalConfig $internalConfig,
        private HyvorPostService $hyvorPostService,
    ) {}

    #[Route('/users', methods: ['GET'])]
    #[ScopeRequired(Scope::USERS_READ)]
    #[OA\Get(
        description: 'Returns the users of the blog along with the number of users used by the plan.',
        summary: 'List users',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the users and usage.',
        content: new OA\JsonContent(properties: [new OA\Property(property: 'users', type: 'array', items: new OA\Items(ref: new Model(type: UserObject::class))), new OA\Property(property: 'used', type: 'integer')]),
    )]
    public function list(
        #[MapQueryString] GetUsersInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();
        $users = $this->userService->getUsers($blog, $input->limit, $input->offset, search: $input->search);

        return new JsonResponse([
            'users' => array_map(
                fn($user) => $this->userObjectFactory->create($user, $blog),
                $users,
            ),
            'used' => $this->usageService->getUsersUsage($blog),
        ]);
    }

    #[Route('/user', methods: ['POST'])]
    #[ScopeRequired(Scope::USERS_WRITE)]
    #[OA\Post(
        description: 'Adds a HYVOR user to the blog with the given role.',
        summary: 'Create a user',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the created user.',
        content: new Model(type: UserObject::class),
    )]
    public function create(
        #[MapRequestPayload] CreateUserInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        if ($this->userService->getUserByHyvorUserId($blog, $input->hyvor_user_id) !== null) {
            throw new UnprocessableEntityHttpException('User is already added to the blog');
        }

        $organizationId = $blog->getOrganizationId();
        assert($organizationId !== null);

        if ($this->internalConfig->getDeployment()->isCloud()) {
            if ($this->usageService->usersLimitReached($blog)) {
                throw new UnprocessableEntityHttpException(self::USERS_LIMIT_MESSAGE);
            }
            try {
                $verification = $this->comms->send(
                    new VerifyMember($organizationId, $input->hyvor_user_id),
                );
            } catch (CommsApiFailedException) {
                throw new UnprocessableEntityHttpException('Unable to verify the user. Please try again later.');
            }

            if (!$verification->isMember()) {
                throw new UnprocessableEntityHttpException('Unable to find the user in the organization');
            }
        }

        $hyvorPost = $this->hyvorPostService->getHyvorPostOfBlog($blog);

        try {
            $user = $this->userService->createUserFromAuthUser($blog, $input->hyvor_user_id, $input->role);
        } catch (HyvorUserNotFoundException) {
            throw new UnprocessableEntityHttpException('Unable to find the user');
        }

        return new JsonResponse($this->userObjectFactory->create($user, $blog));
    }

    #[Route('/user/guest', methods: ['POST'])]
    #[ScopeRequired(Scope::USERS_WRITE)]
    #[OA\Post(
        description: 'Creates a guest user (an author without a HYVOR account).',
        summary: 'Create a guest user',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the created guest user.',
        content: new Model(type: UserObject::class),
    )]
    public function createGuest(
        #[MapRequestPayload] CreateGuestUserInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        if ($this->internalConfig->getDeployment()->isCloud() && $this->usageService->usersLimitReached($blog)) {
            throw new UnprocessableEntityHttpException(self::USERS_LIMIT_MESSAGE);
        }

        $user = $this->userService->createGuestUser($blog, $input->name);

        return new JsonResponse($this->userObjectFactory->create($user, $blog));
    }

    #[Route('/user/{id}', methods: ['PATCH'])]
    #[ScopeRequired(Scope::USERS_WRITE)]
    #[OA\Patch(
        description: 'Updates a user of the blog. Only the provided fields are updated.',
        summary: 'Update a user',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the updated user.',
        content: new Model(type: UserObject::class),
    )]
    public function update(
        #[MapBlogEntity] User $user,
        #[MapRequestPayload] UpdateUserInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        if ($input->status !== null && $user->getRole() === UserRole::ADMIN) {
            throw new UnprocessableEntityHttpException('You cannot update the status of the admin');
        }

        if (
            $input->slug !== null &&
            ($existing = $this->userService->getUserBySlug($blog, $input->slug)) !== null &&
            $existing->getId() !== $user->getId()
        ) {
            throw new UnprocessableEntityHttpException('Slug already taken');
        }

        $updates = [];
        if ($input->hyvor_user_id !== null) {
            $updates['hyvor_user_id'] = $input->hyvor_user_id;
        }
        if ($input->role !== null) {
            $updates['role'] = $input->role;
        }
        if ($input->status !== null) {
            $updates['status'] = $input->status;
        }
        if ($input->slug !== null) {
            $updates['slug'] = $input->slug;
        }
        if ($input->email !== null) {
            $updates['email'] = $input->email;
        }
        if ($input->website_url !== null) {
            $updates['website_url'] = $input->website_url;
        }
        if ($input->picture_url !== null) {
            $updates['picture_url'] = $input->picture_url;
        }
        if ($input->social_facebook !== null) {
            $updates['social_facebook'] = $input->social_facebook;
        }
        if ($input->social_twitter !== null) {
            $updates['social_twitter'] = $input->social_twitter;
        }
        if ($input->social_linkedin !== null) {
            $updates['social_linkedin'] = $input->social_linkedin;
        }
        if ($input->social_youtube !== null) {
            $updates['social_youtube'] = $input->social_youtube;
        }
        if ($input->social_tiktok !== null) {
            $updates['social_tiktok'] = $input->social_tiktok;
        }
        if ($input->social_instagram !== null) {
            $updates['social_instagram'] = $input->social_instagram;
        }
        if ($input->social_github !== null) {
            $updates['social_github'] = $input->social_github;
        }

        $user = $this->userService->updateUser($user, $updates);

        return new JsonResponse($this->userObjectFactory->create($user, $blog));
    }

    #[Route('/user/{id}', methods: ['DELETE'])]
    #[ScopeRequired(Scope::USERS_WRITE)]
    #[OA\Delete(
        description: 'Removes a user from the blog.',
        summary: 'Delete a user',
    )]
    #[OA\Response(response: 200, description: 'The user was deleted.')]
    public function delete(#[MapBlogEntity] User $user): JsonResponse
    {
        if ($user->getRole() === UserRole::ADMIN) {
            throw new UnprocessableEntityHttpException('Cannot delete the admin');
        }

        $this->userService->deleteUser($user);

        return new JsonResponse();
    }

    #[Route('/user/{id}/slug-available', methods: ['GET'])]
    #[ScopeRequired(Scope::USERS_READ)]
    #[OA\Get(
        description: 'Checks whether a slug can be used by the user.',
        summary: 'Check user slug availability',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns whether the slug is available.',
        content: new OA\JsonContent(properties: [new OA\Property(property: 'available', type: 'boolean')]),
    )]
    public function checkSlugAvailability(
        #[MapBlogEntity] User $user,
        #[MapQueryString] CheckUserSlugAvailableInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();
        $slugUser = $this->userService->getUserBySlug($blog, $input->slug);

        return new JsonResponse([
            'available' => $slugUser === null || $slugUser->getId() === $user->getId(),
        ]);
    }

    #[Route('/user/{id}/variant', methods: ['POST'])]
    #[ScopeRequired(Scope::USERS_WRITE)]
    #[OA\Post(
        description: 'Creates the translation (variant) of a user profile for a language.',
        summary: 'Create a user variant',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the created variant.',
        content: new Model(type: UserVariantObject::class),
    )]
    public function createVariant(
        #[MapBlogEntity] User $user,
        #[MapRequestPayload] CreateUserVariantInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $language = $this->languageService->getLanguageById($blog, $input->language_id);
        if ($language === null) {
            throw new NotFoundHttpException('Language not found');
        }

        $variant = $this->userService->createUserVariant($user, $language);

        return new JsonResponse($this->userVariantObjectFactory->create($variant, $user, $blog));
    }

    #[Route('/user/{id}/variant', methods: ['PATCH'])]
    #[ScopeRequired(Scope::USERS_WRITE)]
    #[OA\Patch(
        description: 'Updates the translation (variant) of a user profile for a language.',
        summary: 'Update a user variant',
    )]
    #[OA\Response(
        response: 200,
        description: 'Returns the updated variant.',
        content: new Model(type: UserVariantObject::class),
    )]
    public function updateVariant(
        #[MapBlogEntity] User $user,
        #[MapRequestPayload] UpdateUserVariantInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $language = $this->languageService->getLanguageById($blog, $input->language_id);
        if ($language === null) {
            throw new NotFoundHttpException('Language not found');
        }

        $variant = $this->userService->getUserVariant($user, $language);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        $variant = $this->userService->updateUserVariant($variant, (array) $input);

        return new JsonResponse($this->userVariantObjectFactory->create($variant, $user, $blog));
    }

    #[Route('/user/{id}/variant', methods: ['DELETE'])]
    #[ScopeRequired(Scope::USERS_WRITE)]
    #[OA\Delete(
        description: 'Deletes the translation (variant) of a user profile for a language.',
        summary: 'Delete a user variant',
    )]
    #[OA\Response(response: 200, description: 'The variant was deleted.')]
    public function deleteVariant(
        #[MapBlogEntity] User $user,
        #[MapRequestPayload] DeleteUserVariantInput $input,
    ): JsonResponse {
        $blog = $this->blogAuthListener->getBlog();

        $language = $this->languageService->getLanguageById($blog, $input->language_id);
        if ($language === null) {
            throw new NotFoundHttpException('Language not found');
        }

        if ($language->isPrimary()) {
            throw new UnprocessableEntityHttpException(
                'Primary language variant cannot be deleted. Delete the user instead',
            );
        }

        $variant = $this->userService->getUserVariant($user, $language);
        if ($variant === null) {
            throw new NotFoundHttpException('Variant not found');
        }

        $this->userService->deleteUserVariant($variant);

        return new JsonResponse();
    }
}
