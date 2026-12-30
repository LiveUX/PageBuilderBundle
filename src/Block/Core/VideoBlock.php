<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageBlock(
    type: 'core.video',
    label: 'Video Embed',
    group: 'Content',
    description: 'YouTube, Vimeo or self-hosted MP4/WebM video with a click-to-load facade (no player scripts or cookies until play).',
    icon: 'circle-play',
    priority: 68,
)]
final class VideoBlock extends AbstractPageBlock
{
    private readonly ImageUrlResolverInterface $imageUrlResolver;

    public function __construct(
        private readonly LinkValidator $linkValidator = new LinkValidator(),
        ?ImageUrlResolverInterface $imageUrlResolver = null,
    ) {
        $this->imageUrlResolver = $imageUrlResolver ?? new PassThroughImageResolver();
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('title', 'Video Title (accessibility label)', 'Product overview')
            ->addLink('url', 'Video URL (YouTube, Vimeo, or .mp4 / .webm)')
            ->addMedia('poster', 'Cover Image (optional)')
            ->addSelect('aspectRatio', 'Aspect Ratio', [
                '16 / 9 (Widescreen)' => '16-9',
                '4 / 3' => '4-3',
                '1 / 1 (Square)' => '1-1',
                '9 / 16 (Vertical / Shorts)' => '9-16',
            ], '16-9', 'style')
            ->addText('caption', 'Caption', '');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $video = $this->parseVideoUrl(is_string($data['url'] ?? null) ? trim($data['url']) : '');

        $data['provider'] = $video['provider'];
        $data['embedUrl'] = $video['embedUrl'];
        $data['fileUrl'] = $video['fileUrl'];
        $data['fileType'] = $video['fileType'];

        $poster = is_string($data['poster'] ?? null) ? trim($data['poster']) : '';
        $resolvedPoster = $poster !== '' ? $this->imageUrlResolver->resolve($poster, 'banner') : null;
        $data['posterUrl'] = $resolvedPoster ?? $video['thumbnailUrl'];
        $data['aspectRatio'] = in_array($data['aspectRatio'] ?? null, ['16-9', '4-3', '1-1', '9-16'], true) ? $data['aspectRatio'] : '16-9';

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return ($resolvedData['provider'] ?? null) !== null;
    }

    /**
     * Builds embed URLs exclusively from validated IDs so arbitrary iframe sources are impossible.
     *
     * @return array{provider: ?string, embedUrl: ?string, fileUrl: ?string, fileType: ?string, thumbnailUrl: ?string}
     */
    private function parseVideoUrl(string $url): array
    {
        $result = ['provider' => null, 'embedUrl' => null, 'fileUrl' => null, 'fileType' => null, 'thumbnailUrl' => null];
        if ($url === '') {
            return $result;
        }

        // Normalize bare relative media paths (e.g. "uploads/promo.mp4" -> "/uploads/promo.mp4") safely
        $candidate = $url;
        if (
            !str_starts_with($candidate, '/')
            && !str_contains($candidate, ':')
            && !str_contains($candidate, '..')
            && !str_contains($candidate, '\\')
            && preg_match('/[\x00-\x1F\x7F<>"\'`]/', $candidate) !== 1
        ) {
            $candidate = '/' . $candidate;
        }

        if (!$this->linkValidator->isSafe($candidate)) {
            return $result;
        }

        $host = preg_replace('/^(www\.|m\.)/', '', strtolower((string) parse_url($candidate, PHP_URL_HOST))) ?? '';
        $isYoutubeHost = in_array($host, ['youtube.com', 'youtube-nocookie.com', 'youtu.be', 'music.youtube.com'], true);
        $isVimeoHost = in_array($host, ['vimeo.com', 'player.vimeo.com'], true);

        if ($isYoutubeHost && preg_match('~(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^#]*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})(?=$|[&#?/])~i', $candidate, $m) === 1) {
            return [
                'provider' => 'youtube',
                'embedUrl' => sprintf('https://www.youtube-nocookie.com/embed/%s?autoplay=1&rel=0', $m[1]),
                'fileUrl' => null,
                'fileType' => null,
                'thumbnailUrl' => sprintf('https://i.ytimg.com/vi/%s/hqdefault.jpg', $m[1]),
            ];
        }

        if ($isVimeoHost && preg_match('~vimeo\.com/(?:video/|manage/videos/|channels/[A-Za-z0-9_-]+/)?(\d{6,12})(?:/([a-f0-9]{6,32}))?(?=$|[&#?/])~i', $candidate, $m) === 1) {
            $vimeoHash = is_string($m[2] ?? null) && $m[2] !== '' ? strtolower($m[2]) : null;
            if ($vimeoHash === null) {
                $rawQuery = (string) parse_url($candidate, PHP_URL_QUERY);
                parse_str($rawQuery, $queryParams);
                $h = $queryParams['h'] ?? null;
                if (is_string($h) && preg_match('/^[a-f0-9]{6,32}$/i', $h) === 1) {
                    $vimeoHash = strtolower($h);
                }
            }
            $embedQuery = $vimeoHash !== null
                ? sprintf('h=%s&autoplay=1&dnt=1', $vimeoHash)
                : 'autoplay=1&dnt=1';

            return [
                'provider' => 'vimeo',
                'embedUrl' => sprintf('https://player.vimeo.com/video/%s?%s', $m[1], $embedQuery),
                'fileUrl' => null,
                'fileType' => null,
                'thumbnailUrl' => null,
            ];
        }

        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));
        if ($scheme !== '' && !in_array($scheme, ['http', 'https'], true)) {
            return $result;
        }

        $path = (string) parse_url($candidate, PHP_URL_PATH);
        if (preg_match('~\.(mp4|webm|ogg)$~i', $path, $m) === 1) {
            $ext = strtolower($m[1]);
            $safeUrl = $this->linkValidator->sanitize($candidate);
            if ($safeUrl !== '' && str_starts_with($safeUrl, '/')) {
                $safeUrl = str_replace([' ', ','], ['%20', '%2C'], $safeUrl);
            }

            return [
                'provider' => 'file',
                'embedUrl' => null,
                'fileUrl' => $safeUrl !== '' ? $safeUrl : null,
                'fileType' => 'video/' . $ext,
                'thumbnailUrl' => null,
            ];
        }

        return $result;
    }
}
