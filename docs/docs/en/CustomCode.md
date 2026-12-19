<script lang="ts">
	const imgCustomCodeCustomCodeBlog = 'https://media.hyvor.com/blogs.hyvor.com/docs/custom-code/custom-code-blog.png';
	const imgCustomCodeCustomCodePost = 'https://media.hyvor.com/blogs.hyvor.com/docs/custom-code/custom-code-post.png';
	const imgCustomCodeCustomCodeTag = 'https://media.hyvor.com/blogs.hyvor.com/docs/custom-code/custom-code-tag.png';
	import { DocsImage } from '@hyvor/design/marketing';
	import IconBrush from '@hyvor/icons/IconBrush';
	import IconPencil from '@hyvor/icons/IconPencil';

	import { Callout, Divider, Tag } from '@hyvor/design/components';
</script>

# Custom Code

You can add custom code to customize your blog, add styles, or integrate third-party services like analytics.

- All custom code can contain HTML and [a limited set of Twig](#twig), with access to [theme variables](/docs/themes-templates#variables).
- Head code will be added before the `</head>` tag.
- Foot code will be added before the `</body>` tag.
- There are three ways to add custom code to your blog:
  - **Blog** - add code to all pages of your blog.
  - **Post** - add code to a specific post.
  - **Tag** - add code to all posts with a specific tag.
- Custom code is added in the **Blog -> Post -> Tag** order.

<h2 id="blog">1. Blog custom code</h2>

You can add custom code to the whole blog in **Settings → Custom Code**. This way, the custom code will be added to all templates in your blog. This is useful for adding services like analytics.

<DocsImage src={imgCustomCodeCustomCodeBlog} alt="Custom code in blog settings" />

<h2 id="post">2. Post custom code</h2>

You can also add custom code a specific post only in **advanced settings in the post editor**. The custom code will then only be added to that post.

<DocsImage src={imgCustomCodeCustomCodePost} alt="Custom code in post settings" />

<h2 id="tag">3. Tag custom code</h2>

You can also define custom code for a tag in **Settings → Tags → <IconPencil /> → Custom Code**. Then, this custom code will be added to the posts that has this tag (not to the tag page itself).

For example, posts that have SVG animations will need an additional Javascript library to play SVG animations. You can assign a "svg" tag to those posts and link to the Javascript library in the custom code of that tag.

<DocsImage src={imgCustomCodeCustomCodeTag} alt="Custom code in tag settings" />

<h2 id="twig">Using Twig in custom code</h2>

Custom code can print [theme variables](/docs/themes-templates#variables) of the current page. For example, to send the post ID to an analytics script:

```html
{% if _post is defined %}
<script>
	analytics.track('post_view', { id: {{ _post.id | json_encode | raw }} });
</script>
{% endif %}
```

For security, custom code is rendered in a sandbox that only allows a small subset of Twig:

- **Tags:** `if` and `for`
- **Filters:** `escape` (or `e`), `raw`, `date`, `default`, `url_encode`, `json_encode`, `length`, `join`, `map`.
- **Tests:** `defined`, `empty`, `null`, `even`, `odd`, `iterable`, `divisible by`, `same as`

Everything else, including other Twig tags, filters, functions, and the theme helpers (like `data()`, `lang`, `asset`, `include`, and `set`), is not available. If your custom code uses something that is not allowed, the page shows a rendering error. If you need more, [edit your theme](/docs/themes#editing) instead.

<Divider margin={30} color="var(--border)" />

<Callout type="info">
	{#snippet icon()}
		<IconBrush />
	{/snippet}
	You can also <a href="/docs/themes#editing">edit your theme</a> to add custom code to your blog.
</Callout>
