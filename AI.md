# How I used AI

I used the stack from the brief (Laravel 13, Scout, Redis and Horizon), 
Spec Kit (https://github.com/github/spec-kit) for planning and analysis, and Codex to help write the code and tests.

I reviewed the code manually and tested the app. 
I checked the live profile, reproduced the zero-likes bug and verified that failed refreshes kept the last good data.

I simulated a lost queue acknowledgement after a database write. 
I haven't tested a real worker crash or production-scale traffic.
