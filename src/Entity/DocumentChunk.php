<?php

// Entité Doctrine pour stocker les chunks

// Pour stocker le texte et son vecteur dans PostgreSQL avec pgvector.
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'document_chunks')]
class DocumentChunk
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'text')]
    private ?string $content = null;

    // Le stockage du vecteur pgvector est géré via un type personnalisé ou du SQL natif 
    // selon la configuration de ton mapping, ici on stocke la représentation textuelle du vecteur '[...]'
    #[ORM\Column(type: 'string', length: 65535)]
    private ?string $embedding = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $source = null;

    // URL d'origine du chunk (page scrapée, ingéré par URL) — colonne source_url.
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $sourceUrl = null;

    // Titre de la fiche (premier H1, ou titre fourni à l'ingestion).
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $title = null;

    // Catégorie/langage dominant (PHP, Symfony, SQL, JS, Linux…).
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $category = null;

    // Position du chunk dans la fiche source (0-based).
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $chunkIndex = 0;

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $createdAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;
        return $this;
    }

    public function getEmbedding(): ?string
    {
        return $this->embedding;
    }

    public function setEmbedding(array|string $embedding): static
    {
        if (is_array($embedding)) {
            $this->embedding = '[' . implode(',', $embedding) . ']';
        } else {
            $this->embedding = $embedding;
        }
        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): static
    {
        $this->source = $source;
        return $this;
    }

    public function getSourceUrl(): ?string
    {
        return $this->sourceUrl;
    }

    public function setSourceUrl(?string $sourceUrl): static
    {
        $this->sourceUrl = $sourceUrl;
        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $this->title = $title;
        return $this;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    public function setCategory(?string $category): static
    {
        $this->category = $category;
        return $this;
    }

    public function getChunkIndex(): int
    {
        return $this->chunkIndex;
    }

    public function setChunkIndex(int $chunkIndex): static
    {
        $this->chunkIndex = $chunkIndex;
        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function setCreatedAt(?\DateTimeInterface $createdAt): static
    {
        $this->createdAt = $createdAt;
        return $this;
    }
}