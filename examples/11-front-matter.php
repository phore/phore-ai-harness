<?php

use Phore\AiHarness\Content\AiFrontMatter;

require dirname(__DIR__) . '/vendor/autoload.php';

final class ArticleHeader
{
    /** Human-readable article title. */
    public string $title;

    /** Workflow status such as draft or published. */
    public string $status;
}

$document = AiFrontMatter::fromFile(
    '/path/to/article.md',
    headerSchema: ArticleHeader::class,
    id: 'article',
    aliases: ['Seite', 'Release-Artikel'],
);

// phore/schema reads class fields and descriptions; prompts can use ID/aliases.

$document->ai_text('Summarize Seite in one sentence.');

// Validate header; retain body.
$published = $document->headerEdit('Set status to published.');

// Retain header.
$expanded = $document->bodyEdit('Expand the introduction to two paragraphs.');

// Edit header and body together.
$renamed = $document->edit('Rename the article to "Release Notes" and update the H1.');

var_dump($published->header, $expanded->body->rawData, $renamed->rawData);
