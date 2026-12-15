# foresi/privacy

The Privacy module of [Foresi](https://foresi.app): the requests of the people a firm keeps data about, for access to their data, a portable copy of it or its erasure. An owner records a request in Settings → Privacy, keeps its deadline of one calendar month (extended by at most two more), sees what every module keeps about the person, and generates the export of their data, a ZIP with `data.json`, a readable `README.html` and the files. A module that keeps data about people provides a `Foresi\Shared\Contract\Privacy\PersonalDataSource`, and writes its records with `Foresi\Privacy\Contract\RecordValues`.

It is part of the core and requires Audit, Identity, Instance, Party and Shared. What it does, the export format, its REST endpoints and MCP tools are in [docs/privacy.md](https://github.com/foresi/foresi/blob/main/docs/privacy.md).

Issues and pull requests go to [foresi/foresi](https://github.com/foresi/foresi).
