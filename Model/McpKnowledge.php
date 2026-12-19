<?php

namespace Kanboard\Plugin\AgentChat\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * The MCP knowledge tools (mcp-tools.json). Reads follow the document page (AccessPolicy::canView),
 * saving follows knowledgeUpsert. Access is checked before anything else, and a missing project or
 * document is refused like a forbidden one. The caller is always a person or agent: without a user
 * every call is refused, since KnowledgeApi would take that for the application token.
 */
class McpKnowledge extends Base
{
    /** Characters of body per get. */
    public const PART = 20000;

    public function search(array $args): array
    {
        $this->assertCanView($args['project_id']);
        $query = trim($args['query']);
        if (mb_strlen($query, 'UTF-8') > KnowledgeModel::MAX_QUERY || ! preg_match('/[\p{L}\p{N}_]/u', $query)) {
            throw new InvalidArgumentException('query needs at least one word and is limited to '.KnowledgeModel::MAX_QUERY.' characters.');
        }
        $limit = (int) ($args['limit'] ?? KnowledgeModel::DEFAULT_LIMIT);
        if ($limit < 1 || $limit > KnowledgeModel::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to '.KnowledgeModel::MAX_LIMIT.'.');
        }

        $hits = (new KnowledgeModel($this->container))->search($args['project_id'], $query, $args['source'] ?? null, $limit);

        return [
            'documents' => array_map(static fn (array $hit): array => [
                'document_id' => $hit['id'],
                'title' => $hit['title'],
                'source' => $hit['source'],
                'url' => $hit['url'],
                'occurred_at' => $hit['occurred_at'] ?: null,
                'snippet' => $hit['snippet'],
            ], $hits),
            // There may be more: the search stops at the limit and does not count the rest.
            'truncated' => count($hits) === $limit,
        ];
    }

    public function get(array $args): array
    {
        $doc = (new KnowledgeModel($this->container))->getById($args['document_id']);
        $this->assertCanView((int) ($doc['project_id'] ?? 0));
        $offset = (int) min($args['offset'] ?? 0, KnowledgeModel::MAX_BODY);
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more.');
        }
        $body = (string) $doc['body'];
        $next = $offset + self::PART;

        return [
            'document_id' => (int) $doc['id'],
            'project_id' => (int) $doc['project_id'],
            'title' => (string) $doc['title'],
            'source' => (string) $doc['source'],
            'key' => (string) $doc['external_id'],
            'author' => (string) $doc['author'],
            'url' => (string) $doc['url'],
            'occurred_at' => (int) $doc['occurred_at'] ?: null,
            'body' => mb_substr($body, $offset, self::PART, 'UTF-8'),
            'next_offset' => $next < mb_strlen($body, 'UTF-8') ? $next : null,
        ];
    }

    public function save(array $args): array
    {
        if (! $this->userSession->isLogged()) {
            throw new AccessDeniedException('Forbidden');
        }
        // "key", not external_id: McpServer refuses a long number in an argument named *_id.
        $fields = array_intersect_key($args, array_flip(['title', 'body', 'url', 'author', 'occurred_at']));
        try {
            $id = (new KnowledgeApi($this->container))->upsert($args['project_id'], $args['source'], $args['key'], $fields)['id'];
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException(str_replace('external_id', 'key', $e->getMessage()), 0, $e);
        }

        return [
            'document_id' => $id,
            'page_url' => $this->helper->url->to('KnowledgeController', 'show', ['plugin' => 'AgentChat', 'id' => $id], '', true),
        ];
    }

    private function assertCanView(int $projectId): void
    {
        if (! $this->userSession->isLogged() || ! (new AccessPolicy($this->container))->canView((int) $this->userSession->getId(), $projectId)) {
            throw new AccessDeniedException('Forbidden');
        }
    }
}
