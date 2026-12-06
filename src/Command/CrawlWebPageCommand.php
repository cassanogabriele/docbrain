<?php

namespace App\Command;

use App\Service\WebPageScraper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'docbrain:crawl',
    description: 'Récupère une page web, extrait le texte pertinent et l\'affiche dans la console.'
)]
class CrawlWebPageCommand extends Command
{
    public function __construct(
        private readonly WebPageScraper $scraper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('url', InputArgument::REQUIRED, 'L\'URL de la page web à aspirer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $url = (string) $input->getArgument('url');

        $io->info(sprintf('Récupération de la page : %s', $url));

        try {
            $result = $this->scraper->scrape($url);
            $text = $result['text'];

            if ($text === '') {
                $io->warning('Aucun texte pertinent n\'a pu être extrait de cette page.');

                return Command::SUCCESS;
            }

            $io->section('Texte extrait');
            $io->writeln($text);

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $io->error(sprintf('Erreur lors de l\'aspiration : %s', $e->getMessage()));

            return Command::FAILURE;
        }
    }
}