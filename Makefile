.PHONY: start repl test test-compact test-coverage test-profile analyse ci build

start repl:
	bin/coqui

test:
	composer test

test-compact:
	composer test -- --compact

test-coverage:
	composer test:coverage

test-profile:
	composer test:profile

analyse:
	composer analyse

ci:
	./scripts/ci-test.sh

build:
	./scripts/build.sh
