# foresi/tags

The Tags module of [Foresi](https://foresi.app): one list of tags for the whole firm, each with a colour of the brand palette. The staff create, rename, recolour, merge and trash tags in Settings → Tags; a tag in the trash comes back with its records for 30 days, then it is removed for good. Any record kind carries tags once its module implements `Foresi\Tags\Contract\TagTarget`.

It requires Audit, Identity, Instance, Shared and Ui. What it does, its contract, REST endpoints and MCP tools are in [docs/tags.md](https://github.com/foresi/foresi/blob/main/docs/tags.md).

Issues and pull requests go to [foresi/foresi](https://github.com/foresi/foresi).
