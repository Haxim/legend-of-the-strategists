<?php
declare(strict_types=1);

namespace LotGD2\Command;

use LotGD2\Game\Social\PodcastReleases;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(name: 'lots:podcasts:refresh', description: 'Refresh the public LOTS podcast release cache.')]
final class RefreshPodcastsCommand extends Command
{
    private const array FEEDS = [
        'ministry-of-podcasts' => '699b4fbff863de959a2b0740',
        'balanceofpower' => 'balanceofpower',
        'strategistspod' => '624b672001207c001233d4a6',
    ];

    public function __construct(private readonly HttpClientInterface $http, private readonly PodcastReleases $episodes)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = time();
        $failed = false;
        foreach (self::FEEDS as $show => $feed) {
            try {
                $response = $this->http->request('GET', 'https://feeds.acast.com/public/shows/' . $feed, [
                    'timeout' => 5, 'max_duration' => 12, 'max_redirects' => 0, 'buffer' => false,
                ]);
                if ($response->getStatusCode() !== 200) {
                    throw new \RuntimeException('Feed unavailable.');
                }
                $body = '';
                foreach ($this->http->stream($response) as $chunk) {
                    $body .= $chunk->getContent();
                    if (strlen($body) > 8 * 1024 * 1024) {
                        $response->cancel();
                        throw new \RuntimeException('Feed exceeds the size limit.');
                    }
                }
                $added = $this->episodes->store(PodcastReleases::parse($show, $body, $now));
                $output->writeln($show . ': ' . $added . ' new public episodes.');
            } catch (\Throwable) {
                $output->writeln('<error>Could not refresh ' . $show . '; previous episodes remain cached.</error>');
                $failed = true;
            }
        }
        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
